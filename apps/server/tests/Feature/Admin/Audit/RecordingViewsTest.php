<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Support\Models\Complaint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AuditLogFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RightsFixtures;

/*
 * Who of the office looked at recordings (plan-WP-24 decision 19): by month and by person, how often, on which basis, and how many without
 * a decision afterwards. Numbers alone: no recording, no patient, no reason.
 */

beforeEach(function (): void {
    $this->withoutVite();
    FlowsFixtures::boot();
    BookingFixtures::shop();
    $this->office = AccessFixtures::staff(['OPS'], 'Nadia Office');
    $this->lead = AccessFixtures::staff(['ML'], 'Lina Lead');
    $this->recorded = fn (?string $personId = null): Recording => Recording::factory()->create(['consult_id' => Consult::factory()->closed()->create([
        'booking_id' => Booking::factory()->create(['status' => 'completed', ...($personId === null ? [] : ['person_id' => $personId])])->id,
    ])->id, 'status' => 'ready']);
    $this->looked = fn (Recording $recording, string $userId, string $purpose, ?string $basis = null, ?string $basisId = null, string $at = '2027-01-10 08:00:00+00'): RecordingAccessLog => RecordingAccessLog::factory()->create([
        'recording_id' => $recording->id, 'user_id' => $userId, 'role' => 'OPS', 'purpose' => $purpose, 'reason' => 'The patient has asked us', 'basis_type' => $basis, 'basis_id' => $basisId, 'started_at' => $at,
    ]);
    OfficeFixtures::signIn(AccessFixtures::staff(['ADM']));
});

/** @return list<array{staff: string, basis: string, views: int, recordings: int, undecided: int}> */
function views24_of(string $query = '?month=2027-01'): array
{
    return AuditLogFixtures::props('/admin/recording-views'.$query)['rows']['data'];
}

it('counts for each person and basis, and how many had no decision afterwards', function (): void {
    $recording = ($this->recorded)();
    $open = Complaint::factory()->create(['consult_id' => $recording->consult_id, 'category' => 'doctor_conduct']);
    $answered = Complaint::factory()->create(['consult_id' => $recording->consult_id, 'category' => 'doctor_conduct']);
    $answered->update(['status' => 'resolved', 'resolution_enc' => 'We have spoken with everybody.', 'resolved_at' => '2027-01-11 08:00:00+00']);
    ($this->looked)($recording, $this->office->id, 'complaint', 'complaint', $open->id);
    ($this->looked)($recording, $this->office->id, 'complaint', 'complaint', $open->id, '2027-01-10 09:00:00+00');
    ($this->looked)($recording, $this->office->id, 'complaint', 'complaint', $answered->id);
    // After the answer: nothing was decided by it any more.
    ($this->looked)(($this->recorded)(), $this->office->id, 'complaint', 'complaint', $answered->id, '2027-01-12 08:00:00+00');
    ($this->looked)($recording, $this->lead->id, 'quality_review', 'quality_sample', QualityReview::factory()->done()->create(['consult_id' => $recording->consult_id, 'done_at' => '2027-01-10 10:00:00+00'])->id);
    ($this->looked)($recording, $this->lead->id, 'incident', 'incident', Incident::factory()->create(['consult_id' => $recording->consult_id])->id);

    expect(views24_of())->toBe([
        ['staff' => 'Nadia Office', 'basis' => 'complaint', 'views' => 4, 'recordings' => 2, 'undecided' => 3],
        ['staff' => 'Lina Lead', 'basis' => 'incident', 'views' => 1, 'recordings' => 1, 'undecided' => 1],
        ['staff' => 'Lina Lead', 'basis' => 'quality_review', 'views' => 1, 'recordings' => 1, 'undecided' => 0],
    ]);
});

it('counts neither patients nor the doctor of the consult, and no other month', function (): void {
    $recording = ($this->recorded)();
    ($this->looked)($recording, (string) Str::uuid7(), 'patient_replay');
    ($this->looked)($recording, (string) Str::uuid7(), 'consult_doctor');
    $basis = (string) Str::uuid7();
    ($this->looked)($recording, $this->office->id, 'incident', 'incident', $basis, '2026-12-31 17:59:59+00');
    ($this->looked)($recording, $this->office->id, 'incident', 'incident', $basis, '2026-12-31 18:00:00+00');

    expect(array_column(views24_of(), 'views'))->toBe([1])->and(array_column(views24_of('?month=2026-12'), 'views'))->toBe([1]);
});

it('tells a reader nothing about a recording of their own side, not even as a number', function (): void {
    [$holder, , , $child] = RightsFixtures::family();
    ($this->looked)(($this->recorded)($child->id), $this->office->id, 'incident', 'incident', (string) Str::uuid7());
    expect(views24_of())->toHaveCount(1);

    $reader = AccessFixtures::staff(['ML']);
    AuditLogFixtures::samePhone($reader, $holder);
    OfficeFixtures::signIn($reader);
    expect(views24_of())->toBe([]);
});

it('opens for an admin and a medical lead, for a month that is one, in pages', function (): void {
    foreach (range(1, 60) as $no) {
        ($this->looked)($recording ??= ($this->recorded)(), (string) Str::uuid7(), 'incident', 'incident', (string) Str::uuid7());
    }
    expect(views24_of())->toHaveCount(50)->and(views24_of('?month=2027-01&page=2'))->toHaveCount(10)
        // Not a month: this one.
        ->and(AuditLogFixtures::props('/admin/recording-views?month=2027-13')['month'])->toBe('2027-01');

    foreach (['ML' => 200, 'OPS' => 403, 'FIN' => 403] as $role => $status) {
        OfficeFixtures::signIn(AccessFixtures::staff([$role]));
        OfficeFixtures::visit('/admin/recording-views')->assertStatus($status);
    }
});

it('reads the month from an index', function (): void {
    DB::statement(<<<'SQL'
        INSERT INTO recording_access_logs (recording_id, user_id, role, purpose, reason, basis_type, basis_id, started_at)
        SELECT uuidv7(), uuidv7(), 'OPS', 'incident', 'A sample of a reason', 'incident', uuidv7(), timestamptz '2025-01-01 00:00:00+00' + n * interval '30 minutes' FROM generate_series(1, 35000) AS n
        SQL);
    DB::statement('ANALYZE recording_access_logs');
    DB::enableQueryLog();
    DB::flushQueryLog();
    views24_of();
    $sent = array_values(array_filter(DB::getQueryLog(), fn (array $one): bool => str_contains($one['query'], 'recording_access_logs')));
    DB::disableQueryLog();
    $plan = collect(DB::select('EXPLAIN '.$sent[0]['query'], $sent[0]['bindings']))->pluck('QUERY PLAN')->implode("\n");

    expect($plan)->toContain('recording_access_logs_office_index')->not->toContain('Seq Scan on recording_access_logs');
});
