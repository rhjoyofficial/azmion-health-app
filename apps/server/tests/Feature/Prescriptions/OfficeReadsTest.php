<?php

declare(strict_types=1);

use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AccessFixtures;
use Tests\Support\RxFixtures;

/*
 * The office reads a signed prescription (plan-WP-17 decision 20 and "Routes"): a supervisor or the medical lead, with a written reason, and
 * the reading stands in the access log of the patient before a word is given out.
 */

beforeEach(function (): void {
    $this->withoutVite(); // no build is needed: here the props are what counts
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->url = "/admin/prescriptions/{$this->prescription->id}";
    $this->reads = fn (): int => DB::table('access_logs')->where('person_id', $this->consult->person_id)->where('basis', 'staff_permission')->count();
});

it('shows only the number until a reason is written', function (): void {
    AccessFixtures::actor(['SUP']);
    $this->get($this->url)->assertInertia(fn (Page $page) => $page->component('admin/prescriptions/show')->where('number', $this->prescription->number)
        ->where('actions.read', "{$this->url}/read")->where('actions.cancel', null)->missing('versions'));
    $this->postJson("{$this->url}/read", ['reason' => 'why'])->assertStatus(422);
    expect(($this->reads)())->toBe(0);
});

it('gives both signed parts for a reason, and writes down who read and why', function (string $role): void {
    $reader = AccessFixtures::actor([$role]);
    $answer = $this->postJson("{$this->url}/read", ['reason' => 'The patient complains about the dose'])->assertOk();

    expect($answer->json('versions'))->toHaveCount(1)
        ->and($answer->json('versions.0.words.diagnosis'))->toBe('Fever')
        ->and($answer->json('versions.0.record.facts'))->toHaveKeys(['allergies', 'pregnancy', 'weight'])
        ->and(($this->reads)())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'prescription.read_by_office')->where('subject_id', $this->prescription->id)->value('actor_user_id'))->toBe($reader->id);
})->with(['SUP', 'ML']);

it('is closed to everybody else, also to who may read in a consult', function (string $role): void {
    AccessFixtures::actor([$role]);
    $this->get($this->url)->assertForbidden();
    $this->postJson("{$this->url}/read", ['reason' => 'The patient complains about the dose'])->assertForbidden();
    expect(($this->reads)())->toBe(0);
})->with(['ADM', 'OPS', 'HW', 'FIN', 'CE']);

it('never shows a draft', function (): void {
    [$other] = RxFixtures::writing();
    $draft = RxFixtures::save($other, [RxFixtures::lineInput()])->assertOk()->json('prescriptionId');
    AccessFixtures::actor(['ML']);
    $this->get("/admin/prescriptions/{$draft}")->assertNotFound();
    $this->postJson("/admin/prescriptions/{$draft}/read", ['reason' => 'The patient complains about the dose'])->assertStatus(409);
});
