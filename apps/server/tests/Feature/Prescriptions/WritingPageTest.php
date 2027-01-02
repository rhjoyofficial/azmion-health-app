<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Doctors\Models\Doctor;
use Database\Factories\Prescriptions\IngredientFactory;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\RxFixtures;
use Tests\Support\VaultFixtures;

/*
 * What the writing page gets from the server (types/prescriptions-pages.d.ts): it builds no address itself, and an earlier prescription
 * that is hidden from this doctor is not there, without a word about it.
 */

beforeEach(function (): void {
    $this->withoutVite(); // no build is needed: here the props are what counts
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->address = "/console/consults/{$this->consult->id}/prescription";
});

it('is one page of the console, with every address it opens or posts to', function (): void {
    $page = $this->get($this->address)->assertOk()->viewData('page');
    expect($page['component'])->toBe('console/consults/prescription');

    $props = $this->getJson($this->address)->assertOk();
    expect($props->json('actions'))->toBe([
        'page' => $this->address, 'save' => $this->address, 'preview' => "{$this->address}/preview", 'allergy' => "{$this->address}/allergies",
        'close' => "/console/consults/{$this->consult->id}/close", 'search' => '/console/medicines', 'back' => "/console/bookings/{$this->consult->booking_id}",
    ])
        ->and($props->json('draft'))->toBeNull()
        ->and($props->json('reasonMinChars'))->toBeInt()->toBeGreaterThan(0)
        ->and($props->json('ownStepUp'))->toMatchArray(['url' => '/step-up'])
        ->and($props->json('ownStepUp.method'))->toBeIn(['pin', 'totp']);
});

it('gives the addresses of the prescription with the first save and on the page', function (): void {
    $saved = RxFixtures::save($this->consult, [RxFixtures::lineInput()])->assertOk();
    $id = $saved->json('prescriptionId');
    $own = ['sign' => "/console/prescriptions/{$id}/sign", 'change' => "/console/prescriptions/{$id}/change", 'cancel' => "/console/prescriptions/{$id}/cancel", 'privateWarnings' => null];

    expect($saved->json('actions'))->toBe($own)
        ->and($this->getJson($this->address)->json('draft.actions'))->toBe($own);
});

it('shows only the earlier prescriptions this doctor may open now, the newest first', function (): void {
    $person = Person::query()->findOrFail($this->consult->person_id);
    $doctorId = Doctor::query()->where('user_id', $this->doctor->id)->valueOrFail('id');
    $of = static fn (string $title, array $more = []) => VaultFixtures::item($person, ['kind' => 'prescription', 'title' => $title, 'occurred_on' => '2026-05-01', ...$more]);
    [$old, $new, $hidden, $report] = [$of('Old'), $of('New', ['occurred_on' => '2026-08-01']), $of('Hidden from this doctor'), $of('A report', ['kind' => 'report'])];
    $of('Not shared');
    foreach ([$old, $new, $hidden, $report] as $paper) {
        VaultFixtures::shareWithDoctor($paper, $doctorId, $this->clock->now()->addDays(3));
    }
    VaultFixtures::hide($hidden, $this->doctor);

    $page = $this->getJson($this->address)->assertOk();
    expect($page->json('patient.papers'))->toBe([
        ['id' => $new->id, 'title' => 'New', 'on' => '2026-08-01', 'url' => "/console/shared-records/{$person->id}/items/{$new->id}"],
        ['id' => $old->id, 'title' => 'Old', 'on' => '2026-05-01', 'url' => "/console/shared-records/{$person->id}/items/{$old->id}"],
    ])->and($page->content())->not->toContain('Hidden from this doctor')->not->toContain('Not shared');

    $this->clock->advance('4 days');
    RxFixtures::freshLogin($this->doctor);
    expect($this->getJson($this->address)->json('patient.papers'))->toBe([]);
});

it('shows the doctor only the own signed paper after the days of reading, and stops it there', function (): void {
    IngredientFactory::named('paracetamol');
    RxFixtures::rules(['paracetamol']);
    [$consult, $doctor] = RxFixtures::writing();
    $prescription = RxFixtures::signed($consult);
    $this->clock->advance('15 days');
    RxFixtures::freshLogin($doctor);

    $this->get("/console/consults/{$consult->id}/prescription")->assertRedirect("/console/prescriptions/{$prescription->id}");
    $this->get("/console/prescriptions/{$prescription->id}")->assertInertia(fn (Page $page) => $page->component('console/consults/own-paper')
        ->where('signed.number', $prescription->number)->where('words.diagnosis', 'Fever')->where('signed.actions.cancel', "/console/prescriptions/{$prescription->id}/cancel")
        ->missing('patient')->missing('draft'));
    RxFixtures::post("/console/prescriptions/{$prescription->id}/cancel", ['reason' => 'She must not take it any more'])->assertOk();

    [$other, $another] = RxFixtures::writing();
    $this->get("/console/prescriptions/{$prescription->id}")->assertNotFound();
    $draft = RxFixtures::save($other, [RxFixtures::lineInput()])->assertOk()->json('prescriptionId');
    $this->get("/console/prescriptions/{$draft}")->assertNotFound();
});
