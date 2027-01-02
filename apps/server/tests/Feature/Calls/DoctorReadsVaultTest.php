<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Models\User;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ItemPages;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\CallScene;
use Tests\Support\ContentFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

uses(RefreshDatabase::class);

/*
 * RL-01 a and RL-02: the doctor of a consult opens the papers in the vault of this patient without a share, and never one the patient
 * hid. The right comes from the consult (DoctorOfConsult), what is hidden from PrivacyFilter: both have to say yes.
 */

beforeEach(function (): void {
    $this->scene = CallScene::booked();
    $this->paper = VaultFixtures::item($this->scene->person);
    $this->sees = function (?VaultItem $item = null, ?User $doctor = null): bool {
        app()->forgetScopedInstances();

        return Gate::forUser(($doctor ?? $this->scene->doctorLogin)->refresh())->allows('viewAsDoctor', $item ?? $this->paper);
    };
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('opens a paper to the doctor before the call and during it, without a share', function (): void {
    expect(($this->sees)())->toBeTrue();
    $this->scene->start();

    expect(($this->sees)())->toBeTrue();
});

it('never opens one that was hidden from everybody or from this doctor', function (): void {
    [$fromAll, $fromDoctor, $fromAnother] = [VaultFixtures::item($this->scene->person), VaultFixtures::item($this->scene->person), VaultFixtures::item($this->scene->person)];
    VaultFixtures::hide($fromAll);
    VaultFixtures::hide($fromDoctor, $this->scene->doctorLogin);
    VaultFixtures::hide($fromAnother, PeopleFixtures::patient('Jamal Uddin')[0]);

    expect(($this->sees)($fromAll))->toBeFalse()->and(($this->sees)($fromDoctor))->toBeFalse()->and(($this->sees)($fromAnother))->toBeTrue();
    $filter = app(PrivacyFilter::class);
    $listed = VaultItem::query()->withoutHiddenFor($this->scene->doctorLogin, $this->scene->person->id)->pluck('id')->sort()->values()->all();
    expect($listed)->toBe(collect([$this->paper->id, $fromAnother->id])->sort()->values()->all())
        ->and($filter->hidesMany([
            [$this->scene->doctorLogin, $this->scene->person->id, $this->paper->id], [$this->scene->doctorLogin, $this->scene->person->id, $fromDoctor->id],
        ], 'vault_item'))->toBe([false, true]);
});

it('opens nothing without a reason', function (Closure $end): void {
    expect(($this->sees)())->toBeTrue();
    $end->call($this);

    expect(($this->sees)($this->paper->refresh()))->toBeFalse();
})->with([
    'the consult was called off' => [fn () => DB::table('bookings')->where('id', $this->scene->bookingId)->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => 'patient'])],
    'the paper was deleted' => [fn () => $this->paper->update(['status' => 'deleted', 'deleted_at' => CarbonImmutable::now()])],
    'the doctor is suspended' => [fn () => DB::table('doctors')->where('id', $this->scene->doctor->id)->update(['status' => 'suspended', 'is_bookable' => false])],
    'the account of the patient is switched off' => [fn () => DeletionFixtures::off($this->scene->person)],
    'the patient was removed' => [fn () => DB::table('persons')->where('id', $this->scene->person->id)->update(['deleted_at' => now()])],
]);

it('opens the paper of no other patient, and to no other doctor', function (): void {
    $other = $this->scene->another();

    expect(($this->sees)(VaultFixtures::item($other->person)))->toBeFalse()->and(($this->sees)(null, $other->doctorLogin))->toBeFalse()
        ->and(($this->sees)(null, PeopleFixtures::patient('Jamal Uddin')[0]))->toBeFalse();
});

it('opens nothing to the next doctor before the patient has said yes to them', function (): void {
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $this->scene->passTo($next);
    $login = RosterFixtures::login($next);
    expect(($this->sees)(null, $login))->toBeFalse()->and(($this->sees)())->toBeFalse();

    app(GiveBookingConsent::class)->handle($this->scene->patient, $this->scene->person->id, $this->scene->bookingId, 1, 'en');
    expect(($this->sees)(null, $login))->toBeTrue();
});

it('sends the picture of a paper to the console, and not after it was hidden', function (): void {
    $paper = VaultPapers::paper($this->scene->person, 1, withBytes: true);
    $link = app(ItemPages::class)->links($paper, 'console.vault.files.show')[0]['url'];
    $open = function () use ($link) {
        app('auth')->forgetGuards();
        $session = FlowsFixtures::webSession($this->scene->doctorLogin, Surface::Console);
        app()->forgetScopedInstances();

        return $this->actingAs($this->scene->doctorLogin)->withSession($session)->get($link);
    };
    $open()->assertOk();
    VaultFixtures::hide($paper);

    $open()->assertNotFound();
});

it('asks for the consult only where no other right stands, so a list of a family costs nothing more', function (): void {
    $asked = 0;
    $before = app(ConsultAccessResolver::class);
    app()->instance(ConsultAccessResolver::class, new class($before, $asked) implements ConsultAccessResolver
    {
        public function __construct(private readonly ConsultAccessResolver $before, public int &$asked) {}

        public function hasConsultWith(User $user, string $personId): bool
        {
            $this->asked++;

            return $this->before->hasConsultWith($user, $personId);
        }
    });
    app()->forgetScopedInstances();
    app(PrivacyFilter::class)->hides($this->scene->patient, $this->scene->person->id, 'vault_item', $this->paper->id);
    expect($asked)->toBe(0);
    app(PrivacyFilter::class)->hides($this->scene->doctorLogin, $this->scene->person->id, 'vault_item', $this->paper->id);

    expect($asked)->toBe(1);
});
