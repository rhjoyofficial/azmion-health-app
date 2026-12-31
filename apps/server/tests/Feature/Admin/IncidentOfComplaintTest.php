<?php

declare(strict_types=1);

use App\Modules\Admin\Models\Incident;
use App\Modules\Admin\Support\IncidentKind;
use App\Modules\Admin\Support\IncidentSeverity;
use App\Modules\Calls\Models\Consult;
use App\Modules\Support\Events\ComplaintBecameIncident;
use App\Modules\Support\Models\Complaint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

uses(RefreshDatabase::class);

/* A complaint that is handed over becomes one incident (plan-WP-24 decision 15), with the words of who hands it over and never the words of the complaint. */

const HANDED24 = 'The patient fell after the call and was hurt.';

beforeEach(function (): void {
    SupportFixtures::boot();
    $this->office = SupportFixtures::staff();
    $this->patient = SupportFixtures::patient();
    $this->case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient));
    $this->hand = fn (array $data = []) => SupportFixtures::post($this->office, "/admin/complaints/{$this->case->id}/escalate", ['note' => HANDED24, 'kind' => 'delay', 'severity' => 'moderate', ...$data]);
});

it('makes one incident with the kind and how bad that a human chose', function (): void {
    ($this->hand)()->assertSessionHasNoErrors();
    $incident = Incident::query()->sole();

    expect($incident->only(['complaint_id', 'reported_by', 'category', 'severity', 'status', 'description_enc', 'person_id']))->toBe(['complaint_id' => $this->case->id, 'reported_by' => $this->office->id,
        'category' => 'delay', 'severity' => 'moderate', 'status' => 'reported', 'description_enc' => HANDED24, 'person_id' => $this->case->person_id])
        ->and($incident->number)->toMatch('/^IN-2027-\d{6}$/')->and(DB::table('incident_events')->count())->toBe(1);
});

it('keeps the same number at a second try', function (): void {
    ($this->hand)();
    $number = Incident::query()->sole()->number;
    ($this->hand)()->assertSessionHasNoErrors();
    ComplaintBecameIncident::dispatch($this->case->id, $this->office->id, 'other', 'low', 'Written a second time, by a job that ran again.');

    expect(Incident::query()->sole())->number->toBe($number)->description_enc->toBe(HANDED24)->and(DB::table('incident_events')->count())->toBe(1);
});

it('names the consult and its shift when the complaint is about a visit', function (): void {
    [$booking] = ComplaintFixtures::visit($this->patient);
    $consult = Consult::factory()->create(['booking_id' => $booking->id, 'person_id' => $booking->person_id, 'doctor_id' => $booking->doctor_id]);
    $case = ComplaintFixtures::taken($this->office, ComplaintFixtures::filed($this->patient, 'technical', visit: $booking->id));
    SupportFixtures::post($this->office, "/admin/complaints/{$case->id}/escalate", ['note' => HANDED24, 'kind' => 'delay', 'severity' => 'low'])->assertSessionHasNoErrors();

    expect(Incident::query()->where('complaint_id', $case->id)->sole()->only(['consult_id', 'person_id']))->toBe(['consult_id' => $consult->id, 'person_id' => $booking->person_id]);
});

it('hands nothing over without a kind, how bad it was, and enough words', function (array $data, string $field): void {
    ($this->hand)($data)->assertSessionHasErrors($field);
    expect(Incident::query()->count())->toBe(0)->and(Complaint::query()->sole()->status)->not->toBe('escalated');
})->with([[['kind' => ''], 'kind'], [['kind' => 'nonsense'], 'kind'], [['severity' => ''], 'severity'], [['severity' => 'awful'], 'severity'], [['note' => 'Too short'], 'note']]);

it('hands over both or none', function (): void {
    DB::table('persons')->where('id', $this->case->person_id)->update(['erased_at' => now()]);
    ($this->hand)();
    expect(Incident::query()->count())->toBe(0)->and(Complaint::query()->sole()->status)->not->toBe('escalated');
});

it('tells whoever looks into it the number of the complaint, and none of its words', function (): void {
    ($this->hand)();
    $page = SupportFixtures::page(AccessFixtures::staff(['ML']), '/admin/incidents/'.Incident::query()->sole()->id);

    expect($page)->toMatchArray(['complaintNumber' => $this->case->number, 'words' => HANDED24])->and(json_encode($page))->not->toContain(ComplaintFixtures::WORDS);
});

it('offers the kinds on the page of the complaint', function (): void {
    expect(SupportFixtures::page($this->office, "/admin/complaints/{$this->case->id}")['incident'])->toMatchArray(['kinds' => array_column(IncidentKind::cases(), 'value'), 'severities' => array_column(IncidentSeverity::cases(), 'value')]);
});
