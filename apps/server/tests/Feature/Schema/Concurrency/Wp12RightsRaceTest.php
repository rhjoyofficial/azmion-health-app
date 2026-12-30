<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Notify\Sms\SmsBinding;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\DataRights\AcceptDeletion;
use App\Modules\Accounts\Actions\Family\RemoveDependant;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Doctors\Support\SlotDesk;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RacePair;

/*
 * R13 and R17 (plan-WP-12, "Races"): a booking, and a payment that comes late, against the accept of "delete my account" and
 * against "remove this child". Two connections that commit, at READ COMMITTED and REPEATABLE READ, ordered by what the
 * database says (RacePair). The meeting point is the row of the person: every side writes it, so one of the two waits, and
 * whoever comes second reads what the first one did. Never both: a person on the way out has no doctor waiting.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    SmsBinding::register(app());
    DeletionFixtures::everythingIsBuilt();
    DeletionFixtures::steppedUp();
    $this->marker = (string) Str::uuid7();
    usleep(2_000);
    $this->pair = new RacePair;
    [$this->user, $this->person, $this->order, $this->slot] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        (new PermissionCatalogueSeeder)->run();
        (new NotificationTemplateSeeder)->run();
        [$user, $person] = BookingFixtures::patient();
        // The admin types the end of the asker's number.
        $phone = '+8801712345678';
        $user->forceFill(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)])->save();
        $slot = BookingFixtures::slot(CalendarFixtures::doctor(), '2027-01-17 09:00');

        return [$user, $person, BookingFixtures::order($user, $person->id, $slot), $slot];
    });
});

afterEach(function (): void {
    // Two tables without an id of their own, which RacePair::down() cannot find by its marker.
    $this->pair->on(function (): void {
        DB::statement('SET session_replication_role = replica');
        DB::delete('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid', [$this->marker, $this->marker]);
        DB::delete('DELETE FROM staff_profiles WHERE user_id >= ?::uuid', [$this->marker]);
    });
    $this->pair->down();
});

/** A deletion this patient asked for, committed. */
function wp12a_e_asked(RacePair $pair, Person $person, User $user): DataRightsRequest
{
    return $pair->committed(fn (): DataRightsRequest => DeletionFixtures::asked($person, $user));
}

/** The accept as an admin sends it, in a request of its own. */
function wp12a_e_accept(User $admin, DataRightsRequest $request, User $asker): Closure
{
    $typed = substr((string) $asker->phone_enc, -3);

    return function () use ($admin, $request, $typed): string {
        app()->forgetScopedInstances();
        DeletionFixtures::steppedUp();

        return app(AcceptDeletion::class)->handle($admin, $request->id, $typed)->status;
    };
}

/** "Remove from family", as the parent sends it, in a request of its own. */
function wp12a_e_remove(User $parent, string $groupId, string $childId): Closure
{
    return function () use ($parent, $groupId, $childId): string {
        app()->forgetScopedInstances();
        DeletionFixtures::steppedUp();
        auth()->setUser($parent);
        app(RemoveDependant::class)->handle($parent, $groupId, $childId);

        return 'removed';
    };
}

function wp12a_e_book(User $user, string $personId, TimeOrder $order): Closure
{
    return function () use ($user, $personId, $order): string {
        app()->forgetScopedInstances();

        return app(BookConsult::class)->handle($user, $personId, $order)->status;
    };
}

function wp12a_e_pay(string $bookingId): Closure
{
    return function () use ($bookingId): string {
        app()->forgetScopedInstances();

        return app(ConfirmBooking::class)->handle($bookingId, PaidBy::free())->value;
    };
}

/** A booking whose hold ran out unpaid, all committed: its payment is still on the way. */
function wp12a_e_ranOut(RacePair $pair, User $user, string $personId, TimeOrder $order): string
{
    $bookingId = $pair->committed(fn (): string => app(BookConsult::class)->handle($user, $personId, $order)->id);
    test()->clock->advance('10 minutes');
    $pair->committed(fn () => app(ReleaseUnpaidBookingsJob::class)->release($bookingId, $order->slotId, app(SlotDesk::class), app(Clock::class)));

    return $bookingId;
}

/** What is left of the two sides: [status of the request, state of the slot, live bookings of the person]. @return array{0: string, 1: string, 2: int} */
function wp12a_e_left(RacePair $pair, string $requestId, string $slotId, string $personId): array
{
    return $pair->on(fn (): array => [
        (string) DB::table('data_rights_requests')->where('id', $requestId)->value('status'),
        CalendarFixtures::state($slotId)[0],
        DB::table('bookings')->where('person_id', $personId)->whereIn('status', ['pending_payment', 'confirmed'])->count(),
    ]);
}

describe('"delete my account"', function (): void {
    beforeEach(function (): void {
        $this->admin = $this->pair->committed(fn (): User => AccessFixtures::staff(['ADM'], 'Admin One'));
        $this->request = wp12a_e_asked($this->pair, $this->person, $this->user);
        $this->accept = wp12a_e_accept($this->admin, $this->request, $this->user);
    });

    it('R13: the booking first: the accept waits and hears that a doctor is booked', function (string $level): void {
        $answer = $this->pair->raceThenAgain($level, wp12a_e_book($this->user, $this->person->id, $this->order), $this->accept);

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'erasure_blocked'])
            ->and(wp12a_e_left($this->pair, $this->request->id, $this->slot, $this->person->id))->toBe(['in_progress', 'held', 1])
            ->and($this->pair->on(fn (): string => (string) DB::table('users')->where('id', $this->user->id)->value('status')))->toBe('active');
    })->with(RacePair::LEVELS);

    it('R13: the accept first: nothing is booked for a person on the way out, and the time stays free', function (string $level): void {
        $answer = $this->pair->raceThenAgain($level, $this->accept, wp12a_e_book($this->user, $this->person->id, $this->order));

        expect($answer['waited'])->toBeTrue()
            ->and($answer['value'])->toBeNull()
            ->and($answer['error'])->toStartWith(NotFoundHttpException::class)
            ->and(wp12a_e_left($this->pair, $this->request->id, $this->slot, $this->person->id))->toBe(['switched_off', 'open', 0]);
    })->with(RacePair::LEVELS);

    it('R17: a late payment first: the consult stands and stops the accept', function (string $level): void {
        $bookingId = wp12a_e_ranOut($this->pair, $this->user, $this->person->id, $this->order);

        $answer = $this->pair->raceThenAgain($level, wp12a_e_pay($bookingId), $this->accept);

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'erasure_blocked'])
            ->and($this->pair->on(fn (): array => BookingFixtures::state($bookingId)))->toBe(['confirmed', null, 'waiting'])
            ->and(wp12a_e_left($this->pair, $this->request->id, $this->slot, $this->person->id))->toBe(['in_progress', 'booked', 1]);
    })->with(RacePair::LEVELS);

    it('R17: the accept first: the payment is too late, all of it is owed back, and nobody is told', function (string $level): void {
        $bookingId = wp12a_e_ranOut($this->pair, $this->user, $this->person->id, $this->order);
        $notices = fn (): int => $this->pair->on(fn (): int => DB::table('notifications')->where('user_id', $this->user->id)->count());
        $before = $notices();

        $answer = $this->pair->raceThenAgain($level, $this->accept, wp12a_e_pay($bookingId));

        expect($answer)->toBe(['waited' => true, 'value' => 'too_late', 'error' => null])
            ->and($this->pair->on(fn (): array => BookingFixtures::state($bookingId)))->toBe(['expired', 'hold_expired_paid', 'pending_payment'])
            ->and($this->pair->on(fn (): ?int => DB::table('bookings')->where('id', $bookingId)->value('refund_bp')))->toBe(10000)
            ->and(wp12a_e_left($this->pair, $this->request->id, $this->slot, $this->person->id))->toBe(['switched_off', 'open', 0])
            ->and($notices())->toBe($before);
    })->with(RacePair::LEVELS);
});

describe('"remove this child"', function (): void {
    beforeEach(function (): void {
        [$this->child, $this->group, $this->childOrder] = $this->pair->committed(function (): array {
            $child = BookingFixtures::child($this->person);
            PeopleFixtures::sync($this->person);

            return [$child->id, FamilyGroup::query()->where('holder_user_id', $this->user->id)->sole()->id, BookingFixtures::order($this->user, $child->id, $this->slot)];
        });
        $this->remove = wp12a_e_remove($this->user, $this->group, $this->child);
        $this->isRemoved = fn (): bool => $this->pair->on(fn (): bool => DB::table('persons')->where('id', $this->child)->value('deleted_at') !== null);
    });

    it('R13: the booking first: the child stays in the family', function (string $level): void {
        $answer = $this->pair->raceThenAgain($level, wp12a_e_book($this->user, $this->child, $this->childOrder), $this->remove);

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'dependant_has_live_items'])
            ->and(($this->isRemoved)())->toBeFalse();
    })->with(RacePair::LEVELS);

    it('R13: the removal first: nothing is booked for a child that is no longer theirs', function (string $level): void {
        $answer = $this->pair->raceThenAgain($level, $this->remove, wp12a_e_book($this->user, $this->child, $this->childOrder));

        expect($answer['waited'])->toBeTrue()
            ->and($answer['error'])->toStartWith(NotFoundHttpException::class)
            ->and(($this->isRemoved)())->toBeTrue()
            ->and($this->pair->on(fn (): array => [CalendarFixtures::state($this->slot)[0], DB::table('bookings')->where('person_id', $this->child)->count()]))->toBe(['open', 0]);
    })->with(RacePair::LEVELS);

    it('R17: a late payment first: the consult stands and the child stays', function (string $level): void {
        $bookingId = wp12a_e_ranOut($this->pair, $this->user, $this->child, $this->childOrder);

        $answer = $this->pair->raceThenAgain($level, wp12a_e_pay($bookingId), $this->remove);

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'dependant_has_live_items'])
            ->and($this->pair->on(fn (): array => BookingFixtures::state($bookingId)))->toBe(['confirmed', null, 'waiting'])
            ->and(($this->isRemoved)())->toBeFalse();
    })->with(RacePair::LEVELS);

    it('R17: the removal first: the payment is too late and all of it is owed back', function (string $level): void {
        $bookingId = wp12a_e_ranOut($this->pair, $this->user, $this->child, $this->childOrder);

        $answer = $this->pair->raceThenAgain($level, $this->remove, wp12a_e_pay($bookingId));

        expect($answer)->toBe(['waited' => true, 'value' => 'too_late', 'error' => null])
            ->and($this->pair->on(fn (): array => BookingFixtures::state($bookingId)))->toBe(['expired', 'hold_expired_paid', 'pending_payment'])
            ->and($this->pair->on(fn (): ?int => DB::table('bookings')->where('id', $bookingId)->value('refund_bp')))->toBe(10000)
            ->and(($this->isRemoved)())->toBeTrue();
    })->with(RacePair::LEVELS);
});

it('the doctor accepts the care of the patient while a time is held: no booking and no money buys that call', function (string $level, string $what): void {
    app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
    {
        public function permissionsFor(User $user): array
        {
            return [AccountPermissions::ACTING_FOR, AccountPermissions::FAMILY];
        }
    });
    [$carer, $invitation, $bookingId] = $this->pair->committed(function () use ($what): array {
        // The doctor as a patient: a second login with the same number.
        [$carer] = BookingFixtures::patient();
        $number = '+8801812345679';
        $carer->forceFill(['phone_enc' => $number, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $number)])->save();
        DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = (SELECT d.user_id FROM doctors d JOIN slots s ON s.doctor_id = d.id WHERE s.id = ?)',
            [$carer->id, $this->slot]);
        $id = (string) Str::uuid7();
        $invitation = AccountInvitation::factory()->create(['id' => $id, 'kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $this->person->id, 'scopes' => ['bookings'],
            'invited_by' => $this->user->id, 'phone_hash' => $carer->phone_hash, 'phone_last3' => substr($number, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456')]);

        return [$carer, $invitation->id, $what === 'pay' ? app(BookConsult::class)->handle($this->user, $this->person->id, $this->order)->id : null];
    });
    $accept = function () use ($carer, $invitation): string {
        app()->forgetScopedInstances();

        return app(AcceptInvitation::class)->handle($carer, $invitation, '123456', [], [])->status;
    };

    $answer = $this->pair->raceThenAgain($level, $accept, $bookingId === null ? wp12a_e_book($this->user, $this->person->id, $this->order) : wp12a_e_pay($bookingId));

    expect($answer)->toBe(['waited' => true, 'value' => $bookingId === null ? null : 'too_late', 'error' => $bookingId === null ? 'own_doctor' : null])
        ->and($this->pair->on(fn (): string => CalendarFixtures::state($this->slot)[0]))->toBe('open')
        ->and($this->pair->on(fn (): array => DB::table('bookings')->where('person_id', $this->person->id)->get(['status', 'refund_bp'])->map(fn (object $row): array => [$row->status, $row->refund_bp])->all()))
        ->toBe($bookingId === null ? [] : [['expired', 10000]]);
})->with(RacePair::LEVELS)->with(['before the booking' => ['book'], 'before the money' => ['pay']]);
