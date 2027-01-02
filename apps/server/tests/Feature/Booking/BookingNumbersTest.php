<?php

declare(strict_types=1);

use App\Core\Reports\Number;
use App\Core\Reports\Part;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Vault\Models\CriticalAlert;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/* What did not happen, by whom, and what is still to come (plan-WP-24 decisions 2 and 6). */

/** @return list<mixed> */
function wp24a_booked(string $key, Span $span, Part ...$by): array
{
    $number = collect(app()->tagged(Number::TAG))->firstOrFail(static fn (Number $one): bool => $one->key() === $key);

    return array_map(static fn (Slice $one): array => [...array_values($one->parts), $one->value], $number->of($span, $by));
}

/** @param  array<string, mixed>  $with */
function wp24a_booking(string $start, array $with): Booking
{
    return Booking::factory()->create(['slot_id' => Slot::factory()->at(CarbonImmutable::parse($start))->create()->id, ...$with]);
}

beforeEach(fn () => TestClock::install('2027-01-15 06:00:00'));

it('counts who did not come on the day it was found, unless the office said that it was none', function (): void {
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-14T18:00:00Z']);
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-15T17:59:59Z']);
    NoShowRecord::factory()->create(['party' => 'doctor', 'detected_at' => '2027-01-15T10:00:00Z']);
    NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-15T18:00:00Z']);
    $none = NoShowRecord::factory()->create(['party' => 'patient', 'detected_at' => '2027-01-15T11:00:00Z']);
    $none->forceFill(['overridden_at' => '2027-01-15T12:00:00Z', 'overridden_by' => User::factory()->kind('staff')->create()->id, 'override_reason' => 'The line of the doctor was down'])->save();

    expect(wp24a_booked('no_shows', Span::day('2027-01-15'), Part::By))->toBe([['doctor', 1], ['patient', 2]])
        ->and(wp24a_booked('no_shows', Span::day('2027-01-15')))->toBe([[3]]);
});

it('counts what was cancelled on the day of the cancelling, and says by whom', function (): void {
    $at = ['status' => 'cancelled', 'cancelled_at' => '2027-01-15T05:00:00Z'];
    $why = static fn (string $reason): array => ['refund_bp' => 10000, 'refund_reason' => $reason, 'refund_decided_at' => '2027-01-15T05:00:00Z'];
    $office = User::factory()->kind('staff')->create();
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, 'cancelled_by' => User::factory()->create()->id, ...$why('patient_cancel')]);
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, 'cancelled_by' => User::factory()->create()->id]);
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, 'cancelled_by' => $office->id, ...$why('office_cancel')]);
    // The office acted for a doctor who cannot come; and nobody did, because the time was over.
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, 'cancelled_by' => $office->id, ...$why('doctor_unavailable')]);
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, ...$why('doctor_unavailable')]);
    // Nobody of us had time.
    wp24a_booking('2027-01-20T05:00:00Z', [...$at, ...$why('instant_queue_timeout')]);
    wp24a_booking('2027-01-15T05:00:00Z', ['status' => 'cancelled', 'cancelled_at' => '2027-01-14T17:00:00Z', 'cancelled_by' => $office->id]);
    $byDoctor = wp24a_booking('2027-01-20T05:00:00Z', []);
    $byDoctor->newQuery()->whereKey($byDoctor->id)->toBase()->update([...$at, 'pay_by' => null, 'cancelled_by' => DB::table('doctors')->where('id', $byDoctor->doctor_id)->value('user_id')]);

    expect(wp24a_booked('bookings_cancelled', Span::day('2027-01-15'), Part::By))->toBe([['doctor', 3], ['office', 1], ['patient', 2], ['system', 1]]);
});

it('counts a call after an alert that was not held as what it is, and against nobody', function (): void {
    $doctor = Doctor::factory()->create();
    Booking::factory()->create(['kind' => 'alert_followup', 'slot_id' => null, 'critical_alert_id' => CriticalAlert::factory(), 'fee_taka' => 0, 'doctor_id' => $doctor->id,
        'status' => 'cancelled', 'cancelled_at' => '2027-01-15T05:00:00Z', 'cancelled_by' => $doctor->user_id]);

    expect(wp24a_booked('bookings_cancelled', Span::day('2027-01-15')))->toBe([[0]])
        ->and(wp24a_booked('alert_calls_not_held', Span::day('2027-01-15'), Part::Kind))->toBe([['alert_followup', 1]])
        ->and(wp24a_booked('alert_calls_not_held', Span::day('2027-01-14')))->toBe([[0]]);
});

it('counts the consults that are still to come on the day of their time, as the list of the bookings shows them', function (): void {
    foreach (['2027-01-15T07:00:00Z' => 'confirmed', '2027-01-15T08:00:00Z' => 'confirmed', '2027-01-15T09:00:00Z' => 'pending_payment', '2027-01-15T18:00:00Z' => 'confirmed'] as $start => $status) {
        wp24a_booking($start, ['status' => $status]);
    }

    expect(wp24a_booked('bookings_coming', Span::day('2027-01-15')))->toBe([[2]])
        ->and(collect(app()->tagged(Number::TAG))->filter(static fn (Number $one): bool => ! $one->isKept())->map->key()->all())->toContain('bookings_coming');
});
