<?php

declare(strict_types=1);

use App\Core\Reports\Number;
use App\Core\Reports\Part;
use App\Core\Reports\Slice;
use App\Core\Reports\Span;
use App\Core\Time\TestClock;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Calls\Models\Consult;
use App\Modules\DoctorPortal\Support\DayNumbers;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Slot;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;

/*
 * The numbers of the consults (plan-WP-24 decisions 1 and 2): a consult belongs to the Dhaka day its call ended, once it is closed with a
 * prescription or without one that was not needed. The same rule as on the page of the doctor (DayNumbers).
 */

/** @param  array<string, mixed>  $booking */
function wp24a_consult(string $endedAt, array $booking = [], int $waitS = 60, int $lengthS = 600, string $closeKind = 'no_prescription', string $status = 'closed'): Consult
{
    $ended = CarbonImmutable::parse($endedAt);
    $started = $ended->subSeconds($lengthS);
    $slot = Slot::factory()->at($started->subSeconds($waitS))->create(array_intersect_key($booking, ['doctor_id' => 1]));
    $booked = Booking::factory()->create(['slot_id' => $slot->id, 'status' => 'completed', ...array_diff_key($booking, ['doctor_id' => 1])]);

    return Consult::factory()->closed()->create(['booking_id' => $booked->id, 'mode' => $booked->mode, 'started_at' => $started, 'ended_at' => $ended,
        ...($status === 'closed' ? ['closed_at' => $ended->addMinute(), 'close_kind' => $closeKind, ...($closeKind === 'unable_to_complete' ? ['service_outcome' => 'not_enough', 'service_outcome_note' => 'The line broke down'] : [])]
            : ['status' => $status, 'closed_at' => null, 'close_kind' => null, 'close_reason_enc' => null, 'closed_by' => null])]);
}

function wp24a_number(string $key): Number
{
    foreach (app()->tagged(Number::TAG) as $number) {
        if ($number->key() === $key) {
            return $number;
        }
    }
    throw new LogicException("no number {$key}");
}

/** @return list<mixed> each slice as its parts and its value */
function wp24a_slices(string $key, Span $span, Part ...$by): array
{
    return array_map(static fn (Slice $one): array => [...array_values($one->parts), $one->value], wp24a_number($key)->of($span, $by));
}

beforeEach(fn () => TestClock::install('2027-01-20 06:00:00'));

it('counts a consult on the Dhaka day its call ended, and only when it was brought to an end', function (): void {
    wp24a_consult('2027-01-14T17:59:59Z');
    wp24a_consult('2027-01-14T18:00:00Z');
    wp24a_consult('2027-01-15T17:59:59Z');
    wp24a_consult('2027-01-15T18:00:00Z');
    wp24a_consult('2027-01-15T10:00:00Z', closeKind: 'unable_to_complete');
    wp24a_consult('2027-01-15T11:00:00Z', status: 'ended');

    expect(wp24a_slices('consults_done', Span::day('2027-01-15')))->toBe([[2]])
        ->and(wp24a_slices('consults_done', Span::days('2027-01-14', '2027-01-16'), Part::Day))->toBe([['2027-01-14', 1], ['2027-01-15', 2], ['2027-01-16', 1]]);
});

it('counts as the page of the doctor does', function (): void {
    $doctor = Doctor::factory()->create();
    foreach (['2027-01-15T04:00:00Z' => 'no_prescription', '2027-01-15T05:00:00Z' => 'no_prescription', '2027-01-15T06:00:00Z' => 'unable_to_complete'] as $at => $kind) {
        wp24a_consult($at, ['doctor_id' => $doctor->id], waitS: 120, lengthS: 300, closeKind: $kind);
    }
    $page = app(DayNumbers::class)->of($doctor->id, CarbonImmutable::parse('2027-01-15T06:00:00Z'));

    expect(wp24a_slices('consults_done', Span::day('2027-01-15'), Part::Doctor))->toBe([[$doctor->id, (int) $page->consults]])
        ->and(wp24a_slices('wait_seconds', Span::day('2027-01-15'), Part::Doctor))->toBe([[$doctor->id, 2 * (int) $page->avg_wait_s]])
        ->and(wp24a_slices('call_seconds', Span::day('2027-01-15'), Part::Doctor))->toBe([[$doctor->id, 2 * (int) $page->avg_duration_s]]);
});

it('waits from the moment somebody stood in the line, and never less than nothing', function (): void {
    wp24a_consult('2027-01-15T04:00:00Z', waitS: 90);
    // The doctor began before the time.
    wp24a_consult('2027-01-15T05:00:00Z', waitS: -240);
    $now = Booking::factory()->instant()->create(['status' => 'completed', 'doctor_id' => Doctor::factory()->create()->id]);
    QueueEntry::factory()->create(['booking_id' => $now->id, 'entered_at' => '2027-01-15T06:00:00Z', 'max_wait_until' => '2027-01-15T06:15:00Z']);
    Consult::factory()->closed()->create(['booking_id' => $now->id, 'started_at' => '2027-01-15T06:05:00Z', 'ended_at' => '2027-01-15T06:15:00Z', 'closed_at' => '2027-01-15T06:16:00Z']);

    expect(wp24a_slices('wait_seconds', Span::day('2027-01-15')))->toBe([[90 + 300]]);
});

it('knows the field, the doctor and the way of a consult, and can be narrowed to one of them', function (): void {
    [$heart, $skin] = [Speciality::factory()->create(), Speciality::factory()->create()];
    wp24a_consult('2027-01-15T04:00:00Z', ['speciality_id' => $heart->id]);
    wp24a_consult('2027-01-15T05:00:00Z', ['speciality_id' => $heart->id, 'mode' => 'audio']);
    wp24a_consult('2027-01-15T06:00:00Z', ['speciality_id' => $skin->id]);
    $fields = [[$heart->id, 2], [$skin->id, 1]];
    sort($fields);

    expect(wp24a_slices('consults_done', Span::day('2027-01-15'), Part::Field))->toBe($fields)
        ->and(wp24a_slices('consults_done', Span::day('2027-01-15'), Part::Mode))->toBe([['audio', 1], ['video', 2]])
        ->and(wp24a_number('consults_done')->of(Span::day('2027-01-15'), [], ['field' => $heart->id])[0]->value)->toBe(2);
});
