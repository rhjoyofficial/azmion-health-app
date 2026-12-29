<?php

declare(strict_types=1);

use App\Modules\Booking\Models\Booking;
use App\Modules\Payments\Actions\Refunds\SettleBookingDebts;
use App\Modules\Payments\Contracts\RefundDoor;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Postings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BookingFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\PayFixtures as Pay;

uses(RefreshDatabase::class);

/*
 * A share that is taken back after the doctor had it on their account (plan-WP-13, rule T7): the balance of the doctor goes below zero,
 * nobody waits for it, and what the doctor earns next fills it. We never ask a doctor to send money.
 */

it('gives the patient the money at once, and the next earning of the doctor fills the gap', function (): void {
    $clock = Pay::boot();
    [$user, $person] = BookingFixtures::signedUp();
    $doctor = CalendarFixtures::doctor();
    $books = app(Postings::class);
    // What ReleaseEarnings, a withdrawal and a batch will do (13c).
    $release = function (Booking $booking) use ($books, $clock, $doctor): void {
        $earning = DoctorEarning::query()->where('booking_id', $booking->id)->sole();
        $entryId = $books->earningsReleased($earning->id, $doctor, $earning->share_taka);
        $earning->forceFill(['released_at' => $clock->now(), 'released_entry_id' => $entryId])->save();
    };
    [$first, $second] = array_map(function (string $at) use ($user, $person, $doctor): Booking {
        $booking = Pay::booked($user, $person->id, BookingFixtures::slot($doctor, $at));
        Pay::paid($user, $booking->id);

        return $booking;
    }, ['2027-01-17 09:00', '2027-01-18 09:00']);
    $release($first);
    $books->withdrawalApproved((string) Str::uuid7(), $doctor, 400);
    $books->payoutPaid((string) Str::uuid7(), $doctor, 400);
    expect(Pay::balances())->toBe([1000 => -400, 1100 => 1000, 2100 => 400, 4110 => 200]);

    DB::table('bookings')->where('id', $first->id)->update(['status' => 'completed']);
    app(RefundDoor::class)->owe($first->id, 10000, 'call_not_enough');
    expect(app(SettleBookingDebts::class)->handle($first->id))->toBeTrue();
    expect(Refund::query()->sole()->only(['status', 'to_send_taka', 'doctor_clawback_taka', 'clawback_account']))
        ->toBe(['status' => 'approved', 'to_send_taka' => 500, 'doctor_clawback_taka' => 400, 'clawback_account' => 'available'])
        ->and(Pay::balances())->toBe([1000 => -400, 1100 => 1000, 2100 => 400, 2110 => -400, 2210 => 500, 4110 => 100]);

    $release($second);
    expect(Pay::balances())->toBe([1000 => -400, 1100 => 1000, 2210 => 500, 4110 => 100]);
    Pay::commitChecks();
});
