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
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Calls\Support\DoctorOfConsult;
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
    // tests/Unit has no database, and the app binds acting for and shares to PersonAccess, which reads persons. The
    // helper cases therefore start from the Core deny-all answers; PersonAccess has its own tests in Feature/Accounts.
    app()->instance(ActingForResolver::class, new NobodyActsFor);
    app()->instance(ConsultAccessResolver::class, new NoConsultAccess);
    app()->instance(ShareResolver::class, new NoShares);
    app()->instance(EmergencyAccessResolver::class, new NoEmergencyAccess);
});

it('binds acting for and shares to the PersonAccess of the request (plan-WP-08 decision 3), and deny-all for the resolvers no module plugs in yet', function (): void {
    // The app's own bindings, not the deny-all instances of beforeEach. Resolving PersonAccess reads nothing.
    foreach ([ActingForResolver::class, ConsultAccessResolver::class, ShareResolver::class, EmergencyAccessResolver::class] as $contract) {
        app()->forgetInstance($contract);
    }
    // Scoped, never a singleton: both contracts answer through the request's one PersonAccess, and a new request gets
    // a new one, so no answer outlives its request.
    $access = app(PersonAccess::class);

    expect(app(ActingForResolver::class))->toBe($access)
        ->and(app(ShareResolver::class))->toBe($access)
        ->and(app(ConsultAccessResolver::class))->toBeInstanceOf(DoctorOfConsult::class)
        ->and(app(EmergencyAccessResolver::class))->toBeInstanceOf(NoEmergencyAccess::class);

    app()->forgetScopedInstances();

    expect(app(ActingForResolver::class))->not->toBe($access)->toBe(app(PersonAccess::class))
        ->and(app(ShareResolver::class))->toBe(app(PersonAccess::class));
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
        public function actsFor(User $user, string $personId, string $scope): bool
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

/** A resolver that says yes to everything and notes what it was asked. */
function kitActingForSpy(): ActingForResolver
{
    return new class implements ActingForResolver
    {
        /** @var list<array{string, string, string}> */
        public array $calls = [];

        public function actsFor(User $user, string $personId, string $scope): bool
        {
            $this->calls[] = [$user->id, $personId, $scope];

            return true;
        }
    };
}

it('asks "acting for" with the scope the policy names (shared base, R2)', function (): void {
    $spy = kitActingForSpy();
    app()->instance(ActingForResolver::class, $spy);
    $stranger = kitUser();
    $note = kitNoteOf(kitUser());

    expect(Gate::forUser($stranger)->allows('view', $note))->toBeTrue()
        ->and($spy->calls)->toBe([[$stranger->id, $note->person_id, 'vault_all']]);
});

it('has no default scope: the contract and the helper both require one', function (): void {
    $contract = (new ReflectionMethod(ActingForResolver::class, 'actsFor'))->getParameters();
    $helper = (new ReflectionMethod(BasePolicy::class, 'actingFor'))->getParameters();

    foreach ([$contract, $helper] as $parameters) {
        expect(array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters))->toBe(['user', 'personId', 'scope'])
            ->and((string) $parameters[2]->getType())->toBe('string')
            ->and($parameters[2]->isOptional())->toBeFalse();
    }
});

it('answers no, without asking the resolver, for a scope that is empty, a wildcard or not a plain word', function (string $scope): void {
    $spy = kitActingForSpy();
    app()->instance(ActingForResolver::class, $spy);
    $policy = new class extends BasePolicy
    {
        public function ask(User $user, string $personId, string $scope): bool
        {
            return $this->actingFor($user, $personId, $scope);
        }
    };

    expect($policy->ask(kitUser(), (string) Str::uuid7(), $scope))->toBeFalse()
        ->and($spy->calls)->toBe([]);
})->with(['empty' => '', 'blank' => ' ', 'wildcard' => '*', 'half a wildcard' => 'vault_*', 'sql wildcard' => '%', 'upper case' => 'Bookings', 'a list' => 'bookings,payments', 'padded' => ' bookings']);

it('passes a plain scope word on to the resolver', function (string $scope): void {
    $spy = kitActingForSpy();
    app()->instance(ActingForResolver::class, $spy);
    $policy = new class extends BasePolicy
    {
        public function ask(User $user, string $personId, string $scope): bool
        {
            return $this->actingFor($user, $personId, $scope);
        }
    };
    $user = kitUser();
    $person = (string) Str::uuid7();

    expect($policy->ask($user, $person, $scope))->toBeTrue()
        ->and($spy->calls)->toBe([[$user->id, $person, $scope]]);
})->with(['profile', 'bookings', 'consult_on_behalf', 'vault_all', 'act_for', 'manage', 'removed_record']);

it('keeps the deny-all default deaf to every scope', function (string $scope): void {
    expect((new NobodyActsFor)->actsFor(kitUser(), (string) Str::uuid7(), $scope))->toBeFalse();
})->with(['bookings', 'manage', 'act_for', '']);

// The container answers shares with PersonAccess since WP-08, so the Core share default is proved here directly.
it('keeps the share default deny-all, with an item or without', function (string $scope): void {
    expect((new NoShares)->hasShare(kitUser(), (string) Str::uuid7(), $scope))->toBeFalse()
        ->and((new NoShares)->hasShare(kitUser(), (string) Str::uuid7(), $scope, (string) Str::uuid7()))->toBeFalse();
})->with(['bookings', 'vault_item', 'manage', '']);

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
