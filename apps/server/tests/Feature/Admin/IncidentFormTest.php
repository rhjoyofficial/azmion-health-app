<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Admin\Models\Incident;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Support\Str;
use Tests\Support\AlertFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RosterFixtures;

/* The form "something went wrong" (DC-20, plan-WP-19 decision 26): on the console and in the admin panel, the same Action behind both. */

const INCIDENT_SAID = 'The patient got the paper of somebody else.';

beforeEach(function (): void {
    $this->withoutVite();
    AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $doctorId = AlertFixtures::doctorId($this->doctor);
    $this->consult = Consult::factory()->create(['booking_id' => Booking::factory()->instant()->create(['person_id' => $this->person->id, 'doctor_id' => $doctorId])->id, 'person_id' => $this->person->id, 'doctor_id' => $doctorId]);
    $this->in = function (User $who, Surface $surface): void {
        app()->forgetScopedInstances();
        OfficeFixtures::signIn($who, $surface);
    };
    $this->said = ['kind' => 'wrong_person', 'severity' => 'low', 'words' => INCIDENT_SAID];
});

it('saves it from the console and from the admin panel, says the number, and gives nothing of it back', function (Surface $surface, string $at): void {
    $who = $surface === Surface::Console ? $this->doctor : FactorsFixtures::user(['ML'], kind: 'staff');
    ($this->in)($who, $surface);
    $props = OfficeFixtures::visit("{$at}/new?consult={$this->consult->id}")->assertOk()->viewData('page')['props'];
    expect($props['consultId'])->toBe($this->consult->id)->and($props['saveUrl'])->toBe(url($at))->and(json_encode($props))->not->toContain($this->person->id);

    $answer = $this->from("{$at}/new")->withHeaders(['X-Inertia' => 'true'])->post($at, [...$this->said, 'consult_id' => $this->consult->id]);
    $incident = Incident::query()->sole();
    expect($answer->status())->toBe(303)->and($answer->headers->get('Location'))->toBe(url("{$at}/new"))
        ->and($incident->only(['reported_by', 'category', 'severity', 'consult_id', 'person_id', 'description_enc']))
        ->toBe(['reported_by' => $who->id, 'category' => 'wrong_person', 'severity' => 'low', 'consult_id' => $this->consult->id, 'person_id' => $this->person->id, 'description_enc' => INCIDENT_SAID])
        ->and((string) json_encode(session()->all()))->toContain($incident->number)->not->toContain('somebody else');
})->with(['console' => [Surface::Console, '/console/incidents'], 'admin' => [Surface::Admin, '/admin/incidents']]);

it('takes no other kind, no other weight, no short text and no consult of somebody else', function (): void {
    ($this->in)($this->doctor, Surface::Console);
    foreach ([['kind' => 'blame'], ['severity' => 'terrible'], ['words' => 'too short'], ['kind' => null], ['consult_id' => 'x']] as $wrong) {
        $this->postJson('/console/incidents', [...$this->said, ...$wrong])->assertStatus(422);
    }
    $other = Consult::factory()->create(['booking_id' => Booking::factory()->instant()->create(['person_id' => $this->person->id])->id, 'person_id' => $this->person->id, 'doctor_id' => null]);
    foreach ([$other->id, (string) Str::uuid7(), 'x'] as $unknown) {
        expect(OfficeFixtures::visit("/console/incidents/new?consult={$unknown}")->status())->toBe(404);
    }
    $this->postJson('/console/incidents', [...$this->said, 'consult_id' => $other->id])->assertNotFound();
    expect(Incident::query()->count())->toBe(0);
});

it('is no door for a patient, a partner or a visitor', function (): void {
    ($this->in)($this->user, Surface::PatientWeb);
    expect($this->postJson('/console/incidents', $this->said)->status())->toBeIn([302, 303, 401, 403, 404]);
    ($this->in)(RosterFixtures::login(RosterFixtures::doctor([], 'Own Patients')), Surface::Admin);
    expect($this->postJson('/admin/incidents', $this->said)->status())->toBeIn([302, 303, 401, 403, 404])
        ->and(Incident::query()->count())->toBe(0);
});
