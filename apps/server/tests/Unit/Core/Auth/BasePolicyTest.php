<?php

declare(strict_types=1);

use App\Core\Auth\BasePolicy;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Core\Auth\Contracts\EmergencyAccessResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Auth\Defaults\NobodyActsFor;
use App\Core\Auth\Defaults\NoConsultAccess;
use App\Core\Auth\Defaults\NoEmergencyAccess;
use App\Core\Auth\Defaults\NoShares;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Fixtures\Core\KitNote;
use Tests\Fixtures\Core\KitNotePolicy;

function kitUser(string $email = 'someone@example.test'): User
{
    return (new User)->forceFill(['id' => (string) Str::uuid7(), 'email' => $email]);
}

function kitNoteOf(User $owner): KitNote
{
    return (new KitNote)->forceFill([
        'id' => (string) Str::uuid7(),
        'owner_id' => $owner->id,
        'person_id' => (string) Str::uuid7(),
        'is_public' => false,
    ]);
}

beforeEach(function (): void {
    Gate::policy(KitNote::class, KitNotePolicy::class);
});

it('binds a deny-all answer for every resolver until a module plugs in', function (): void {
    expect(app(ActingForResolver::class))->toBeInstanceOf(NobodyActsFor::class)
        ->and(app(ConsultAccessResolver::class))->toBeInstanceOf(NoConsultAccess::class)
        ->and(app(ShareResolver::class))->toBeInstanceOf(NoShares::class)
        ->and(app(EmergencyAccessResolver::class))->toBeInstanceOf(NoEmergencyAccess::class);
});

it('says no on every helper by default, as a 404 not a 403', function (): void {
    $stranger = kitUser();
    $note = kitNoteOf(kitUser());

    $answer = Gate::forUser($stranger)->inspect('view', $note);

    expect($answer->denied())->toBeTrue()
        ->and($answer->status())->toBe(404);
});

it('lets the owner view, so the deny above is the helpers and not a broken policy', function (): void {
    $owner = kitUser();

    expect(Gate::forUser($owner)->allows('view', kitNoteOf($owner)))->toBeTrue();
});

it('changes the answer when a module binds a real resolver', function (string $contract, object $yes): void {
    $stranger = kitUser();
    $note = kitNoteOf(kitUser());
    expect(Gate::forUser($stranger)->allows('view', $note))->toBeFalse();

    app()->instance($contract, $yes);

    expect(Gate::forUser($stranger)->allows('view', $note))->toBeTrue();
})->with([
    'acting for' => [ActingForResolver::class, new class implements ActingForResolver
    {
        public function actsFor(User $user, string $personId): bool
        {
            return true;
        }
    }],
    'consult' => [ConsultAccessResolver::class, new class implements ConsultAccessResolver
    {
        public function hasConsultWith(User $user, string $personId): bool
        {
            return true;
        }
    }],
    'share' => [ShareResolver::class, new class implements ShareResolver
    {
        public function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool
        {
            return true;
        }
    }],
    'emergency access' => [EmergencyAccessResolver::class, new class implements EmergencyAccessResolver
    {
        public function hasOpenWindow(User $user, string $personId): bool
        {
            return true;
        }
    }],
]);

it('passes the user, the person, the scope and the item to the resolver', function (): void {
    $spy = new class implements ShareResolver
    {
        /** @var list<array{string, string, string, ?string}> */
        public array $calls = [];

        public function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool
        {
            $this->calls[] = [$user->id, $personId, $scope, $itemId];

            return false;
        }
    };
    app()->instance(ShareResolver::class, $spy);
    $stranger = kitUser();
    $note = kitNoteOf(kitUser());

    Gate::forUser($stranger)->allows('view', $note);

    expect($spy->calls)->toBe([[$stranger->id, $note->person_id, 'vault_item', $note->id]]);
});

it('denies an ability the policy does not define, even to the owner', function (): void {
    $owner = kitUser();

    expect(Gate::forUser($owner)->allows('delete', kitNoteOf($owner)))->toBeFalse()
        ->and(Gate::forUser($owner)->allows('forceDelete', kitNoteOf($owner)))->toBeFalse();
});

it('denies a guest without calling the policy', function (): void {
    expect(Gate::forUser(null)->allows('view', kitNoteOf(kitUser())))->toBeFalse();
});

it('lets before() refuse early, even the owner', function (): void {
    $locked = kitUser('locked@example.test');

    expect(Gate::forUser($locked)->allows('view', kitNoteOf($locked)))->toBeFalse()
        ->and(Gate::forUser($locked)->allows('update', kitNoteOf($locked)))->toBeFalse();
});

it('makes before() unable to grant: final and typed to return only false or null', function (): void {
    $before = new ReflectionMethod(BasePolicy::class, 'before');

    expect($before->isFinal())->toBeTrue()
        ->and((string) $before->getReturnType())->toBe('?false')
        ->and((new ReflectionClass(BasePolicy::class))->isAbstract())->toBeTrue()
        ->and(method_exists(BasePolicy::class, '__call'))->toBeFalse();
});
