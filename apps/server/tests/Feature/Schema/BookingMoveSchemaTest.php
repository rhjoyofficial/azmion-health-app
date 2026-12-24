<?php

declare(strict_types=1);

use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Payments\Models\Checkout;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * A booking moves to another time and stays the same booking (plan-WP-12 decision 28), with every trigger and every foreign
 * key on, a consult and a checkout behind it. The order of the five statements is the only one the guards let through; the
 * two shorter ways are refused, so nobody "simplifies" the Action later.
 */

const WP12A_MOVE_HOLD = '2027-01-10 10:10:00+00';

beforeEach(function (): void {
    $from = Slot::factory()->at(CarbonImmutable::parse('2027-02-01 09:00', 'UTC'), 30)->create();
    $this->to = Slot::factory()->at(CarbonImmutable::parse('2027-02-02 09:00', 'UTC'), 30)->create(['doctor_id' => $from->doctor_id]);
    $this->booking = Booking::factory()->create(['slot_id' => $from->id, 'status' => 'confirmed']);
    $this->from = $from;
    DB::table('slots')->where('id', $from->id)->update(['status' => 'booked', 'booking_id' => $this->booking->id]);
    $this->consult = Consult::factory()->waiting()->create(['booking_id' => $this->booking->id]);
    $checkout = Checkout::factory()->create(['person_id' => $this->booking->person_id, 'purpose_id' => $this->booking->id]);
    DB::table('bookings')->where('id', $this->booking->id)->update(['checkout_id' => $checkout->id]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

/** The five statements of a move, one after the other. @return array<string, Closure> */
function wp12a_move_steps(object $test): array
{
    $slot = fn (Slot $slot) => DB::table('slots')->where('id', $slot->id);
    $booking = fn () => DB::table('bookings')->where('id', $test->booking->id);

    return [
        'hold the new time' => fn (): int => $slot($test->to)->where('status', 'open')->update(['status' => 'held', 'hold_expires_at' => WP12A_MOVE_HOLD]),
        'the booking lets go' => fn (): int => $booking()->update(['status' => 'rescheduled']),
        'the old time is free' => fn (): int => $slot($test->from)->update(['status' => 'open']),
        'the booking takes the new time' => fn (): int => $booking()->update(['status' => 'confirmed', 'slot_id' => $test->to->id, 'scheduled_start' => $test->to->starts_at]),
        'the new time is booked' => fn (): int => $slot($test->to)->update(['status' => 'booked', 'booking_id' => $test->booking->id, 'hold_expires_at' => null]),
    ];
}

function wp12a_move_slot(Slot $slot): array
{
    return (array) DB::table('slots')->where('id', $slot->id)->first(['status', 'booking_id', 'hold_expires_at']);
}

it('moves one booking to another time and keeps its number, consult and checkout', function (): void {
    $before = DB::table('bookings')->where('id', $this->booking->id)->first(['number', 'checkout_id', 'fee_taka']);

    foreach (wp12a_move_steps($this) as $name => $step) {
        expect($step())->toBe(1, $name);
    }

    expect(DB::table('bookings')->where('id', $this->booking->id)->first(['status', 'slot_id', 'scheduled_start']))
        ->toEqual((object) ['status' => 'confirmed', 'slot_id' => $this->to->id, 'scheduled_start' => '2027-02-02 09:00:00+00'])
        ->and(DB::table('bookings')->where('id', $this->booking->id)->first(['number', 'checkout_id', 'fee_taka']))->toEqual($before)
        ->and(wp12a_move_slot($this->from))->toBe(['status' => 'open', 'booking_id' => null, 'hold_expires_at' => null])
        ->and(wp12a_move_slot($this->to))->toBe(['status' => 'booked', 'booking_id' => $this->booking->id, 'hold_expires_at' => null])
        ->and(DB::table('consults')->where('id', $this->consult->id)->first(['booking_id', 'doctor_id', 'status']))
        ->toEqual((object) ['booking_id' => $this->booking->id, 'doctor_id' => $this->from->doctor_id, 'status' => 'waiting']);
});

it('leaves the old time off sale when the doctor will not be there', function (string $mark): void {
    DB::table('slots')->where('id', $this->from->id)->update(['release_to' => $mark]);

    foreach (wp12a_move_steps($this) as $step) {
        $step();
    }

    expect(wp12a_move_slot($this->from)['status'])->toBe($mark);
})->with(['blocked', 'void']);

it('refuses the shorter ways', function (): void {
    $steps = wp12a_move_steps($this);
    $take = fn (): int => DB::table('bookings')->where('id', $this->booking->id)->update(['slot_id' => $this->to->id, 'scheduled_start' => $this->to->starts_at]);

    schemaRefuses($take, 'still names booking');
    schemaRefuses($steps['the old time is free'], 'carries live booking');
    // Nobody holds the new time.
    schemaRefuses(function () use ($steps): void {
        $steps['the booking lets go']();
        $steps['the old time is free']();
        $steps['the booking takes the new time']();
    }, 'is open: a live booking needs a held or booked slot');
    // A time another patient has.
    $other = Booking::factory()->create(['slot_id' => $this->to->id, 'status' => 'confirmed']);
    schemaRefuses(function () use ($steps): void {
        $steps['the booking lets go']();
        $steps['the old time is free']();
        $steps['the booking takes the new time']();
    }, 'bookings_one_live_per_slot_unique');
    expect($other->slot_id)->toBe($this->to->id);
});
