<?php

declare(strict_types=1);

use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Crypto\BlindIndex;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\CaregiverLink;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Jobs\ReleaseUnpaidBookingsJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Calls\Actions\MoveConsult;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Support\SlotDesk;
use App\Modules\Payments\Support\FeeKey;
use App\Modules\Payments\Support\FeeRows;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RacePair;

/*
 * The races of booking a time (plan-WP-12, "Races"): two connections that commit, at READ COMMITTED and at REPEATABLE READ,
 * ordered by what the database says and never by a pause (RacePair). At REPEATABLE READ a side that lost gets SQLSTATE 40001
 * and the Action does its work once more; raceThenAgain() is that rule.
 *
 * First the walls of the database alone (migration 012000), with raw rows as a careless Action would write them.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->doctor, $this->slot] = $this->pair->committed(function (): array {
        $doctor = CalendarFixtures::doctor();

        return [$doctor, book12_slot($doctor, '2027-01-17 09:00')];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

/** A free half hour of this doctor, Dhaka time. */
function book12_slot(string $doctorId, string $start): string
{
    return (string) DB::table('slots')->insertGetId([
        'doctor_id' => $doctorId, 'speciality_id' => CalendarFixtures::primary($doctorId), 'starts_at' => CalendarFixtures::at($start),
        'ends_at' => DB::raw("'".CalendarFixtures::at($start)."'::timestamptz + interval '30 minutes'"), 'modes' => '{video,audio}',
        'status' => 'open', 'release_to' => 'open',
    ]);
}

/** The row alone, with no hold before it: only the guard of the database stands in the way. */
function book12_row(string $slotId, array $values = []): string
{
    $slot = DB::table('slots')->where('id', $slotId)->first();
    $booking = Booking::factory()->make(['slot_id' => null, 'doctor_id' => $slot->doctor_id, 'scheduled_start' => $slot->starts_at,
        'speciality_id' => $slot->speciality_id, 'status' => 'pending_payment', ...$values]);

    return (string) DB::table('bookings')->insertGetId([...$booking->getAttributes(), 'slot_id' => $slotId]);
}

describe('the walls of the database', function (): void {
    it('refuses a live booking on a time that was let go a moment before', function (string $level): void {
        $this->pair->committed(fn (): int => CalendarFixtures::hold($this->slot));

        $answer = $this->pair->raceThenAgain($level,
            fn (): int => CalendarFixtures::release($this->slot),
            fn (): string => book12_row($this->slot),
        );

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => '23514'])
            ->and($this->pair->on(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['open', 'open'])
            ->and($this->pair->on(fn (): int => DB::table('bookings')->where('slot_id', $this->slot)->count()))->toBe(0);
    })->with(RacePair::LEVELS);

    it('refuses to let a time go that a live booking took a moment before', function (string $level): void {
        $this->pair->committed(fn (): int => CalendarFixtures::hold($this->slot));

        $answer = $this->pair->raceThenAgain($level,
            fn (): string => book12_row($this->slot),
            fn (): int => CalendarFixtures::release($this->slot),
        );

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => '23514'])
            ->and($this->pair->on(fn (): array => CalendarFixtures::state($this->slot))[0])->toBe('held')
            ->and($this->pair->on(fn (): int => DB::table('bookings')->where('slot_id', $this->slot)->count()))->toBe(1);
    })->with(RacePair::LEVELS);
});

/** A patient and what they send to book this time, all committed. @return array{0: User, 1: string, 2: TimeOrder} */
function book12_ready(RacePair $pair, string $slotId): array
{
    return $pair->committed(function () use ($slotId): array {
        [$user, $person] = BookingFixtures::patient();

        return [$user, $person->id, BookingFixtures::order($user, $person->id, $slotId)];
    });
}

/** @param  array{0: User, 1: string, 2: TimeOrder}  $ready */
function book12_book(array $ready): string
{
    return app(BookConsult::class)->handle(...$ready)->id;
}

function book12_pay(string $bookingId): string
{
    return app(ConfirmBooking::class)->handle($bookingId, PaidBy::free())->value;
}

function book12_runOut(string $bookingId, string $slotId): string
{
    app(ReleaseUnpaidBookingsJob::class)->release($bookingId, $slotId, app(SlotDesk::class), app(Clock::class));

    return (string) DB::table('bookings')->where('id', $bookingId)->value('status');
}

/** The cancel of a booking nobody paid, in the order every Action keeps: the slot, the booking, the consult. CancelBooking is it. */
function book12_cancel(string $bookingId, string $slotId): string
{
    app(SlotDesk::class)->lock($slotId);
    $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
    if ($booking->status !== 'pending_payment') {
        return "was {$booking->status}";
    }
    $booking->transitionTo('cancelled');
    app(MoveConsult::class)->handle($bookingId, 'cancelled');
    app(SlotDesk::class)->free($slotId);

    return $booking->status;
}

describe('the races of the Actions', function (): void {
    beforeEach(function (): void {
        $this->pair->committed(fn () => BookingFixtures::shop());
        $this->state = fn (string $bookingId): array => $this->pair->on(fn (): array => BookingFixtures::state($bookingId));
        $this->slotState = fn (): string => $this->pair->on(fn (): string => CalendarFixtures::state($this->slot)[0]);
        $this->liveOnSlot = fn (): int => $this->pair->on(fn (): int => DB::table('bookings')->where('slot_id', $this->slot)
            ->whereIn('status', ['pending_payment', 'confirmed'])->count());
    });

    it('R1: of two patients who want one time one gets it and the other hears that it is taken', function (string $level): void {
        $one = book12_ready($this->pair, $this->slot);
        $two = book12_ready($this->pair, $this->slot);

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_book($one), fn (): string => book12_book($two));

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_taken'])
            ->and(($this->liveOnSlot)())->toBe(1)
            ->and($this->pair->on(fn (): ?string => DB::table('bookings')->where('slot_id', $this->slot)->value('person_id')))->toBe($one[1])
            ->and(($this->slotState)())->toBe('held');
    })->with(RacePair::LEVELS);

    it('R2: a time that is held while the plan loses it stays held and does not come back on sale', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_book($ready), fn (): array => app(ReconcileSlots::class)->handle($this->doctor));

        expect($answer['error'])->toBeNull()
            ->and($answer['waited'])->toBeTrue()
            ->and($this->pair->on(fn (): array => CalendarFixtures::state($this->slot)))->toBe(['held', 'void']);
    })->with(RacePair::LEVELS);

    it('R2: a time the plan has just lost is not sold', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);

        $answer = $this->pair->raceThenAgain($level, fn (): array => app(ReconcileSlots::class)->handle($this->doctor), fn (): string => book12_book($ready));

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_taken'])
            ->and(($this->slotState)())->toBe('void')
            ->and(($this->liveOnSlot)())->toBe(0);
    })->with(RacePair::LEVELS);

    it('R3: one login never has more unpaid bookings than allowed, for whomever it books', function (string $level): void {
        // The parent holds one time already; then two bookings for two people at the same moment.
        // The role of a family manager is not what is raced, and this database holds no roles: the key is given here.
        app()->bind(PermissionLookup::class, fn (): PermissionLookup => new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return [AccountPermissions::ACTING_FOR];
            }
        });
        [$user, $parentId] = $ready = book12_ready($this->pair, $this->slot);
        [$orders, $children] = $this->pair->committed(function () use ($ready, $user, $parentId): array {
            book12_book($ready);
            $children = [BookingFixtures::child($parent = Person::query()->findOrFail($parentId))->id, BookingFixtures::child($parent)->id];
            $orders = array_map(fn (string $childId, string $at): TimeOrder => BookingFixtures::order($user, $childId, book12_slot($this->doctor, $at)),
                $children, ['2027-01-17 10:00', '2027-01-17 11:00']);

            return [$orders, $children];
        });

        $answer = $this->pair->raceThenAgain($level,
            fn (): string => book12_book([$user, $children[0], $orders[0]]),
            function () use ($user, $children, $orders): string {
                // A request of its own: the side process starts with what the first one has read and for whom it acts.
                app()->forgetScopedInstances();

                return book12_book([$user, $children[1], $orders[1]]);
            },
        );

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'too_many_unpaid'])
            ->and($this->pair->on(fn (): int => DB::table('bookings')->where('booked_by_user_id', $user->id)->where('status', 'pending_payment')->count()))->toBe(2);
    })->with(RacePair::LEVELS);

    it('one login gives a time up and holds the next at the same moment: the hold counts what was given up', function (string $level, bool $cancelFirst): void {
        // Four times were given up before, five are allowed.
        [$user, $personId, $next, $held, $version] = $this->pair->committed(function (): array {
            [$user, $person] = BookingFixtures::patient();
            for ($i = 0; $i < 4; $i++) {
                MyBookingFixtures::cancel($user, BookingFixtures::held($user, $person->id, $this->slot)->id, null);
                app()->forgetScopedInstances();
            }
            $held = BookingFixtures::held($user, $person->id, $this->slot);
            $next = BookingFixtures::order($user, $person->id, book12_slot($this->doctor, '2027-01-17 11:00'));

            return [$user, $person->id, $next, $held, MyBookingFixtures::version($held->id)];
        });
        $cancel = fn (): string => MyBookingFixtures::cancel($user, $held->id, null, version: $version)->status;
        $hold = function () use ($user, $personId, $next): string {
            app()->forgetScopedInstances();

            return app(BookConsult::class)->handle($user, $personId, $next)->status;
        };

        $answer = $this->pair->raceThenAgain($level, ...($cancelFirst ? [$cancel, $hold] : [$hold, $cancel]));

        expect($answer)->toBe(['waited' => true, 'value' => $cancelFirst ? null : 'cancelled', 'error' => $cancelFirst ? 'too_many_unpaid' : null]);
    })->with(RacePair::LEVELS)->with(['the cancel first' => [true], 'the hold first' => [false]]);

    it('one person never gets two consults at one time, with two doctors at the same moment', function (string $level): void {
        [$user, $personId, $order] = book12_ready($this->pair, $this->slot);
        $other = $this->pair->committed(fn (): TimeOrder => BookingFixtures::order($user, $personId, book12_slot(CalendarFixtures::doctor(), '2027-01-17 09:15')));

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_book([$user, $personId, $order]), fn (): string => book12_book([$user, $personId, $other]));

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'time_clash'])
            ->and($this->pair->on(fn (): int => DB::table('bookings')->where('person_id', $personId)->count()))->toBe(1);
    })->with(RacePair::LEVELS);

    it('R14: the price changes while a booking is written: the price that was shown, or a no, and never a third one', function (string $level, bool $priceFirst): void {
        $ready = book12_ready($this->pair, $this->slot);
        [$staff, $speciality] = $this->pair->committed(fn (): array => [User::factory()->create(), CalendarFixtures::primary($this->doctor)]);
        $price = fn (): string => app(FeeRows::class)->begin(new FeeKey($speciality, 'scheduled', 'video', null), 700, null, $staff, 'Race')->id;
        $book = fn (): string => book12_book($ready);

        $answer = $this->pair->raceThenAgain($level, $priceFirst ? $price : $book, $priceFirst ? $book : $price);

        // Neither waits for the other: the booking is sold at the price that stands when it is written.
        $sold = $this->pair->on(fn (): object => DB::table('bookings as b')->join('fee_schedules as f', 'f.id', '=', 'b.fee_schedule_id')->where('b.slot_id', $this->slot)
            ->sole(['b.fee_taka as sold', 'f.fee_taka as listed']));
        expect($answer['error'])->toBeNull()
            ->and([$sold->sold, $sold->listed])->toBe([BookingFixtures::FEE, BookingFixtures::FEE])
            ->and($this->pair->on(fn (): int => DB::table('fee_schedules')->where('speciality_id', $speciality)->where('mode', 'video')->whereNull('valid_to')->value('fee_taka')))->toBe(700);

        // From now on a page that still shows the old price gets a no and holds nothing.
        $late = book12_ready($this->pair, $this->pair->committed(fn (): string => book12_slot($this->doctor, '2027-01-17 11:00')));
        expect($this->pair->on(fn (): array => RacePair::outcome(fn (): string => book12_book($late))))->toBe(['value' => null, 'error' => 'price_changed'])
            ->and($this->pair->on(fn (): string => CalendarFixtures::state($late[2]->slotId)[0]))->toBe('open');
    })->with(RacePair::LEVELS)->with(['the price first' => [true], 'the booking first' => [false]]);

    it('the doctor is given the care of the patient while the time is held: no money buys that call', function (string $level, string $what): void {
        [$user, $personId, $order, $share] = $this->pair->committed(function () use ($what): array {
            (new NotificationTemplateSeeder)->run();
            [$user, $person] = BookingFixtures::patient();
            [$carer] = BookingFixtures::patient();
            $number = '+88017'.random_int(10000000, 99999999);
            $carer->forceFill(['phone_enc' => $number, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $number)])->save();
            DB::statement('UPDATE users SET phone_hash = p.phone_hash, phone_enc = p.phone_enc FROM users p WHERE p.id = ? AND users.id = (SELECT user_id FROM doctors WHERE id = ?)', [$carer->id, $this->doctor]);
            $order = BookingFixtures::order($user, $person->id, $this->slot);
            $held = $what === 'pay' ? app(BookConsult::class)->handle($user, $person->id, $order)->id : null;
            // The share as AcceptInvitation writes it: the row of the person first, then the link and what it opens.
            $share = function () use ($person, $user, $carer): string {
                app()->forgetScopedInstances();

                return DB::transaction(function () use ($person, $user, $carer): string {
                    app(PersonGuard::class)->lock($person->id);
                    $link = CaregiverLink::factory()->active()->create(['person_id' => $person->id, 'caregiver_user_id' => $carer->id, 'invited_by' => $user->id]);
                    AccessGrant::factory()->create(['person_id' => $person->id, 'grantee_type' => 'user', 'grantee_id' => $carer->id, 'scope' => 'bookings',
                        'source' => 'caregiver_link', 'caregiver_link_id' => $link->id, 'valid_from' => now()->subMinute(), 'granted_by' => $user->id]);

                    return 'shared';
                });
            };

            return [$user, $person->id, $held ?? $order, $share];
        });
        $second = function () use ($what, $user, $personId, $order): string {
            app()->forgetScopedInstances();

            return $what === 'pay' ? book12_pay($order) : book12_book([$user, $personId, $order]);
        };

        $answer = $this->pair->raceThenAgain($level, $share, $second);

        expect($answer)->toBe(['waited' => true, 'value' => $what === 'pay' ? 'too_late' : null, 'error' => $what === 'pay' ? null : 'own_doctor'])
            ->and(($this->slotState)())->toBe('open')
            ->and($this->pair->on(fn (): int => DB::table('bookings')->where('person_id', $personId)->where('status', 'confirmed')->count()))->toBe(0);
        if ($what === 'pay') {
            expect($this->pair->on(fn (): ?int => DB::table('bookings')->where('id', $order)->value('refund_bp')))->toBe(10000);
        }
    })->with(RacePair::LEVELS)->with(['before the booking' => ['book'], 'before the money' => ['pay']]);

    it('R4: paid at the moment the hold runs out, the payment first: the booking stands', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($ready));
        $this->clock->advance('10 minutes');

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_pay($bookingId), fn (): string => book12_runOut($bookingId, $this->slot));

        expect($answer)->toBe(['waited' => true, 'value' => 'confirmed', 'error' => null])
            ->and(($this->state)($bookingId))->toBe(['confirmed', null, 'waiting'])
            ->and(($this->slotState)())->toBe('booked');
    })->with(RacePair::LEVELS);

    it('R4: paid at the moment the hold runs out, the clean-up first: the time is taken again', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($ready));
        $this->clock->advance('10 minutes');

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_runOut($bookingId, $this->slot), fn (): string => book12_pay($bookingId));

        expect($answer)->toBe(['waited' => true, 'value' => 'retaken', 'error' => null])
            ->and(($this->state)($bookingId))->toBe(['confirmed', null, 'waiting'])
            ->and(($this->slotState)())->toBe('booked');
    })->with(RacePair::LEVELS);

    it('R5: a late payment and another patient want one time, the other patient first: all the money goes back', function (string $level): void {
        $late = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($late));
        $this->clock->advance('10 minutes');
        $this->pair->committed(fn (): string => book12_runOut($bookingId, $this->slot));
        $other = book12_ready($this->pair, $this->slot);

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_book($other), fn (): string => book12_pay($bookingId));

        expect($answer)->toBe(['waited' => true, 'value' => 'too_late', 'error' => null])
            ->and(($this->state)($bookingId))->toBe(['expired', 'hold_expired_paid', 'pending_payment'])
            ->and($this->pair->on(fn (): ?int => DB::table('bookings')->where('id', $bookingId)->value('refund_bp')))->toBe(10000)
            ->and(($this->liveOnSlot)())->toBe(1);
    })->with(RacePair::LEVELS);

    it('R5: a late payment and another patient want one time, the payment first: the other hears that it is taken', function (string $level): void {
        $late = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($late));
        $this->clock->advance('10 minutes');
        $this->pair->committed(fn (): string => book12_runOut($bookingId, $this->slot));
        $other = book12_ready($this->pair, $this->slot);

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_pay($bookingId), fn (): string => book12_book($other));

        expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_taken'])
            ->and(($this->state)($bookingId))->toBe(['confirmed', null, 'waiting'])
            ->and(($this->liveOnSlot)())->toBe(1);
    })->with(RacePair::LEVELS);

    it('R6: cancelled at the moment it is paid, the cancel first: the money goes back', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($ready));

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_cancel($bookingId, $this->slot), fn (): string => book12_pay($bookingId));

        expect($answer)->toBe(['waited' => true, 'value' => 'cancelled_before', 'error' => null])
            ->and(($this->state)($bookingId))->toBe(['cancelled', 'hold_expired_paid', 'cancelled'])
            ->and(($this->slotState)())->toBe('open');
    })->with(RacePair::LEVELS);

    it('R6: cancelled at the moment it is paid, the payment first: the cancel sees a paid booking', function (string $level): void {
        $ready = book12_ready($this->pair, $this->slot);
        $bookingId = $this->pair->committed(fn (): string => book12_book($ready));

        $answer = $this->pair->raceThenAgain($level, fn (): string => book12_pay($bookingId), fn (): string => book12_cancel($bookingId, $this->slot));

        expect($answer)->toBe(['waited' => true, 'value' => 'was confirmed', 'error' => null])
            ->and(($this->slotState)())->toBe('booked');
    })->with(RacePair::LEVELS);
});
