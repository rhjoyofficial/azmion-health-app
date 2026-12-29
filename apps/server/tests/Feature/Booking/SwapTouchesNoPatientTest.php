<?php

declare(strict_types=1);

use App\Modules\Doctors\Actions\Roster\RemoveShiftMember;
use App\Modules\Doctors\Actions\Roster\Swap\WithdrawShiftSwap;
use App\Modules\Doctors\Actions\Roster\TickShifts;
use App\Modules\Doctors\Events\DutyMemberReplaced;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\MyBookingFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SwapFixtures;

uses(RefreshDatabase::class);

/*
 * The patient's half of a shift swap (plan-WP-12 decision 32; Joy, D8, CR-24): there is nothing to build, and this is the proof. A
 * shift and a booked time of one doctor never overlap, whichever of the two comes first, so no swap can take a doctor away from a
 * patient. If that guard is ever loosened this file goes red, and then DutyMemberReplaced needs a listener that takes the way of
 * decision 31 ("your doctor cannot come").
 *
 * The shift is on Sunday 17 January 2027, 8 am to 12 noon in Dhaka; now is two days before.
 */

beforeEach(function (): void {
    $this->clock = SwapFixtures::boot();
    BookingFixtures::shop();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    [$this->user, $this->person] = BookingFixtures::patient();
    // The nearest times that can be sold: right before and right after the shift, of both doctors.
    foreach ([[$this->duty, '2027-01-17 07:30'], [$this->duty, '2027-01-17 12:00'], [$this->other, '2027-01-17 07:00'], [$this->other, '2027-01-17 12:30']] as [$doctor, $start]) {
        MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($doctor->id, $start));
    }
    // Last: the request belongs to the office from here on.
    $this->ops = AccessFixtures::actor(['OPS']);
});

/**
 * The bookings, their slots and their history, for "nothing was changed". Without `release_to`: it says what a time becomes when the
 * patient lets it go, and the calendar of both doctors is worked out again after a swap.
 *
 * @return list<mixed>
 */
function wp12a_b_patients(): array
{
    return [
        DB::table('bookings')->orderBy('id')->get()->toArray(),
        DB::table('slots')->whereNotNull('booking_id')->orderBy('id')->get(['id', 'doctor_id', 'status', 'booking_id', 'starts_at', 'ends_at'])->toArray(),
        DB::table('booking_status_history')->count(),
        DB::table('notifications')->where('user_id', test()->user->id)->count(),
    ];
}

/** Held or booked times inside a live shift of the same doctor. */
function wp12a_b_overlaps(): int
{
    return (int) DB::scalar(<<<'SQL'
        SELECT count(*) FROM slots s JOIN duty_shift_members m ON m.doctor_id = s.doctor_id AND m.checked_out_at IS NULL
          JOIN duty_shifts d ON d.id = m.duty_shift_id AND d.starts_at < s.ends_at AND d.ends_at > s.starts_at
         WHERE s.status IN ('held', 'booked') AND d.status <> 'cancelled'
        SQL);
}

it('finds no booking a swap could touch, in every state a swap can reach', function (Closure $swap, string $status): void {
    $before = wp12a_b_patients();
    $request = $swap($this);

    expect(SwapFixtures::read($request)->status)->toBe($status)
        ->and(wp12a_b_overlaps())->toBe(0)
        ->and(wp12a_b_patients())->toEqual($before)
        ->and(DB::table('bookings')->where('status', 'confirmed')->count())->toBe(4);
})->with([
    'asked' => [fn ($t) => SwapFixtures::ask($t->shift, $t->duty, $t->other), 'open'],
    'accepted by the colleague' => [fn ($t) => SwapFixtures::accepted($t->shift, $t->duty, $t->other), 'open'],
    'refused by the colleague' => [fn ($t) => SwapFixtures::answer(SwapFixtures::ask($t->shift, $t->duty, $t->other), $t->other, false), 'colleague_declined'],
    'approved' => [fn ($t) => SwapFixtures::approve($t->ops, SwapFixtures::accepted($t->shift, $t->duty, $t->other)), 'approved'],
    'given up, and somebody else named' => [fn ($t) => SwapFixtures::approve($t->ops, SwapFixtures::ask($t->shift, $t->duty), $t->other), 'approved'],
    'declined' => [fn ($t) => SwapFixtures::decline($t->ops, SwapFixtures::accepted($t->shift, $t->duty, $t->other)), 'declined'],
    'taken back' => [function ($t) {
        $request = SwapFixtures::ask($t->shift, $t->duty, $t->other);
        app(WithdrawShiftSwap::class)->handle(RosterFixtures::login($t->duty), $request);

        return $request;
    }, 'withdrawn'],
    'closed, because the seat was taken away' => [function ($t) {
        $request = SwapFixtures::ask($t->shift, $t->duty, $t->other);
        app(RemoveShiftMember::class)->handle($t->ops, $t->shift, RosterFixtures::seat($t->shift, $t->duty), RosterFixtures::version($t->shift), 'Needed elsewhere');

        return $request;
    }, 'closed'],
    'run out, because the shift began' => [function ($t) {
        $request = SwapFixtures::ask($t->shift, $t->duty, $t->other);
        $t->clock->set(CarbonImmutable::parse('2027-01-17 02:01:00', 'UTC'));
        app(TickShifts::class)->handle();

        return $request;
    }, 'expired'],
]);

it('offers no time of a doctor who is on that shift, before a swap and after it', function (): void {
    $refused = function (string $doctorId, string $start): void {
        expect(fn () => DB::transaction(fn (): string => BookingFixtures::slot($doctorId, $start)))->toThrow(QueryException::class, 'the slot cannot be open');
    };
    $refused($this->duty->id, '2027-01-17 09:00');
    SwapFixtures::approve($this->ops, SwapFixtures::accepted($this->shift, $this->duty, $this->other));
    $refused($this->other->id, '2027-01-17 09:00');

    expect(wp12a_b_overlaps())->toBe(0);
});

it('gives no seat to a colleague who has a patient at that time', function (): void {
    $request = SwapFixtures::accepted($this->shift, $this->duty, $this->other);
    // The patient books in a request of their own, then the office goes on.
    app()->forgetScopedInstances();
    $booking = MyBookingFixtures::paid($this->user, $this->person->id, BookingFixtures::slot($this->other->id, '2027-01-17 10:00'));
    AccessFixtures::signIn($this->ops);
    $refused = RosterFixtures::refused(fn () => SwapFixtures::approve($this->ops, $request));

    expect($refused)->not->toBe([])
        ->and(RosterFixtures::seat($this->shift, $this->other))->toBeNull()
        ->and($booking->refresh()->status)->toBe('confirmed')
        ->and(wp12a_b_overlaps())->toBe(0);
});

it('has no listener for a swap: there is no patient to tell', function (): void {
    expect(Event::hasListeners(DutyMemberReplaced::class))->toBeFalse();
});
