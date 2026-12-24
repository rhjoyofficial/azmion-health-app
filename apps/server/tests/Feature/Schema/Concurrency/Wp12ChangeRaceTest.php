<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ConfirmBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CancelBy;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RacePair;

/*
 * The races of moving and cancelling (plan-WP-12, R6 with the real cancel, R12, R18): two connections that commit, at READ COMMITTED
 * and at REPEATABLE READ, in both orders. Whatever wins: one booked time or none, one debt or none, and no time that is lost.
 */

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    Queue::fake();
    $this->pair = new RacePair;
    [$this->user, $this->personId, $this->doctor, $this->from, $this->to, $this->booking] = $this->pair->committed(function (): array {
        BookingFixtures::shop();
        [$user, $person] = BookingFixtures::patient();
        $doctor = CalendarFixtures::doctor();
        [$from, $to] = [BookingFixtures::slot($doctor, '2027-01-18 09:00'), BookingFixtures::slot($doctor, '2027-01-19 09:00')];

        return [$user, $person->id, $doctor, $from, $to, MyBookingFixtures::paid($user, $person->id, $from)];
    });
    $this->version = $this->pair->on(fn (): string => MyBookingFixtures::version($this->booking->id));
    /** [booking status, share, time], then what the two slots are. */
    $this->end = fn (): array => $this->pair->on(function (): array {
        $row = DB::table('bookings')->where('id', $this->booking->id)->first();

        return [$row->status, $row->refund_bp, $row->slot_id === $this->to ? 'to' : 'from', CalendarFixtures::state($this->from)[0], CalendarFixtures::state($this->to)[0]];
    });
});

afterEach(function (): void {
    $this->pair->down();
});

function wp12a_b_race_move(User $user, Booking $booking, string $slotId, string $version): string
{
    app()->forgetScopedInstances();

    return app(MoveBooking::class)->handle($user, $booking->person_id, $booking->id, $slotId, $version)->status;
}

function wp12a_b_race_cancel(User $user, Booking $booking, string $version, ?int $shown = 10000): string
{
    app()->forgetScopedInstances();

    return app(CancelBooking::class)->handle($booking->id, CancelBy::side($user, $shown, null, $version))->status;
}

it('R12: moved and cancelled at one moment, the move first: it stands at the new time and nothing is owed', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version),
        fn (): string => wp12a_b_race_cancel($this->user, $this->booking, $this->version),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain('StaleWrite')
        ->and(($this->end)())->toBe(['confirmed', null, 'to', 'open', 'booked']);
})->with(RacePair::LEVELS);

it('R12: moved and cancelled at one moment, the cancel first: both times are free and the debt stands', function (string $level): void {
    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_b_race_cancel($this->user, $this->booking, $this->version),
        fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain('StaleWrite')
        ->and(($this->end)())->toBe(['cancelled', 10000, 'from', 'open', 'open']);
})->with(RacePair::LEVELS);

it('R12: two moves of one booking to two times: one booked time, the others free', function (string $level): void {
    $third = $this->pair->committed(fn (): string => BookingFixtures::slot($this->doctor, '2027-01-20 09:00'));

    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version),
        fn (): string => wp12a_b_race_move($this->user, $this->booking, $third, $this->version),
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain('StaleWrite')
        ->and(($this->end)())->toBe(['confirmed', null, 'to', 'open', 'booked'])
        ->and($this->pair->on(fn (): string => CalendarFixtures::state($third)[0]))->toBe('open')
        ->and($this->pair->on(fn (): int => DB::table('booking_moves')->where('booking_id', $this->booking->id)->count()))->toBe(1);
})->with(RacePair::LEVELS);

it('counts a double press of cancel, and of move, once', function (string $level, string $what): void {
    $press = fn (): string => $what === 'cancel'
        ? wp12a_b_race_cancel($this->user, $this->booking, $this->version)
        : wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version);

    $answer = $this->pair->raceThenAgain($level, $press, $press);

    expect($answer)->toBe(['waited' => true, 'value' => $what === 'cancel' ? 'cancelled' : 'confirmed', 'error' => null])
        ->and($this->pair->on(fn (): int => DB::table('booking_status_history')->where('booking_id', $this->booking->id)->where('to_status', $what === 'cancel' ? 'cancelled' : 'rescheduled')->count()))->toBe(1)
        ->and($this->pair->on(fn (): int => DB::table('audit_logs')->where('subject_id', $this->booking->id)->whereIn('action', ['booking.cancelled', 'booking.moved'])->count()))->toBe(1);
})->with(RacePair::LEVELS)->with(['cancel', 'move']);

it('two people cancel at one moment: one debt, and the second hears that the page is old', function (string $level): void {
    $caregiver = $this->pair->committed(function (): User {
        $caregiver = User::factory()->create();

        // The right to act is not what is raced: the office stands in for the second person.
        return $caregiver;
    });

    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_b_race_cancel($this->user, $this->booking, $this->version),
        fn (): string => app(CancelBooking::class)->handle($this->booking->id, CancelBy::office($caregiver, true, null, 'asked by phone', $this->version))->status,
    );

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toContain('StaleWrite')
        ->and($this->pair->on(fn (): ?string => DB::table('bookings')->where('id', $this->booking->id)->value('refund_reason')))->toBe('patient_cancel');
})->with(RacePair::LEVELS);

it('R18: two bookings of one person moved to overlapping times: one move, one clash', function (string $level): void {
    [$second, $overlap, $version] = $this->pair->committed(function (): array {
        $other = CalendarFixtures::doctor();
        $second = MyBookingFixtures::paid($this->user, $this->personId, BookingFixtures::slot($other, '2027-01-18 15:00'));

        return [$second, BookingFixtures::slot($other, '2027-01-19 09:15'), MyBookingFixtures::version($second->id)];
    });

    $answer = $this->pair->raceThenAgain($level,
        fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version),
        fn (): string => wp12a_b_race_move($this->user, $second, $overlap, $version),
    );

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'time_clash'])
        ->and(($this->end)())->toBe(['confirmed', null, 'to', 'open', 'booked'])
        ->and($this->pair->on(fn (): string => CalendarFixtures::state($overlap)[0]))->toBe('open')
        ->and($this->pair->on(fn (): string => CalendarFixtures::state($second->slot_id)[0]))->toBe('booked');
})->with(RacePair::LEVELS);

it('a move and another patient want one time: one gets it, the other keeps what they had', function (string $level, bool $moveFirst): void {
    [$other, $otherId, $order] = $this->pair->committed(function (): array {
        [$other, $person] = BookingFixtures::patient();

        return [$other, $person->id, BookingFixtures::order($other, $person->id, $this->to)];
    });
    $move = fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version);
    $book = function () use ($other, $otherId, $order): string {
        app()->forgetScopedInstances();

        return app(BookConsult::class)->handle($other, $otherId, $order)->status;
    };

    $answer = $moveFirst ? $this->pair->raceThenAgain($level, $move, $book) : $this->pair->raceThenAgain($level, $book, $move);

    expect($answer)->toBe(['waited' => true, 'value' => null, 'error' => 'slot_taken'])
        ->and(($this->end)())->toBe($moveFirst ? ['confirmed', null, 'to', 'open', 'booked'] : ['confirmed', null, 'from', 'booked', 'held']);
})->with(RacePair::LEVELS)->with(['the move first' => [true], 'the other patient first' => [false]]);

it('a move to a time that the plan of the doctor loses at that moment: booked and marked, or refused', function (string $level, bool $moveFirst): void {
    // The doctor has no weekly plan at all, so the reconcile withdraws every free time.
    $move = fn (): string => wp12a_b_race_move($this->user, $this->booking, $this->to, $this->version);
    $reconcile = fn (): array => app(ReconcileSlots::class)->handle($this->doctor);

    $answer = $moveFirst ? $this->pair->raceThenAgain($level, $move, $reconcile) : $this->pair->raceThenAgain($level, $reconcile, $move);

    expect($answer['waited'])->toBeTrue()->and($answer['error'])->toBe($moveFirst ? null : 'slot_taken')
        ->and($this->pair->on(fn (): array => CalendarFixtures::state($this->to)))->toBe($moveFirst ? ['booked', 'void'] : ['void', 'void']);
})->with(RacePair::LEVELS)->with(['the move first' => [true], 'the plan first' => [false]]);

it('R6: an unpaid time let go at the moment it is paid: the money goes back, or the cancel hears that the page is old', function (string $level, bool $cancelFirst): void {
    [$held, $version] = $this->pair->committed(function (): array {
        $held = BookingFixtures::held($this->user, $this->personId, $this->to);

        return [$held, MyBookingFixtures::version($held->id)];
    });
    $cancel = fn (): string => wp12a_b_race_cancel($this->user, $held, $version, null);
    $pay = fn (): string => app(ConfirmBooking::class)->handle($held->id, PaidBy::practice())->value;

    $answer = $cancelFirst ? $this->pair->raceThenAgain($level, $cancel, $pay) : $this->pair->raceThenAgain($level, $pay, $cancel);

    expect($answer['waited'])->toBeTrue()
        ->and($this->pair->on(fn (): array => BookingFixtures::state($held->id)))->toBe($cancelFirst ? ['cancelled', 'hold_expired_paid', 'cancelled'] : ['confirmed', null, 'waiting']);
    $cancelFirst ? expect($answer['value'])->toBe('cancelled_before') : expect($answer['error'])->toContain('StaleWrite');
})->with(RacePair::LEVELS)->with(['the cancel first' => [true], 'the payment first' => [false]]);
