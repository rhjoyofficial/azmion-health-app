<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* The list a supervisor ends consults from (plan-WP-17 decision 24, the button of WP-19): the doctor and the hour, no patient, and nothing of the own side. */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RxFixtures::bootWithRoles();
    [$this->consult, $this->doctor] = RxFixtures::treating();
    $this->rows = fn (): array => $this->get('/console/office/unfinished')->assertOk()->viewData('page')['props']['rows'];
});

it('names the doctor and never the patient, and only after the time for it is over', function (): void {
    $supervisor = RxFixtures::supervisor();
    expect(($this->rows)())->toBe([]);
    $this->clock->advance('2 hours');
    RxFixtures::onConsole($supervisor);
    $page = $this->get('/console/office/unfinished')->assertOk();
    $rows = $page->viewData('page')['props']['rows'];

    expect($rows)->toHaveCount(1)
        ->and(array_keys($rows[0]))->toBe(['doctorName', 'endedAt', 'closeUrl'])
        ->and($page->getContent())->not->toContain((string) DB::table('persons')->where('id', $this->consult->person_id)->value('display_name'))->not->toContain($this->consult->person_id);
    RxFixtures::post($rows[0]['closeUrl'], ['reason' => 'The doctor is in hospital'])->assertOk();
    expect(($this->rows)())->toBe([]);
});

it('has no line for a consult of the own side, whose close would be refused', function (): void {
    $supervisor = RxFixtures::supervisor();
    // The supervisor is the patient.
    DB::table('persons')->where('user_id', $supervisor->id)->update(['user_id' => null]);
    DB::table('persons')->where('id', $this->consult->person_id)->update(['user_id' => $supervisor->id]);
    $this->clock->advance('2 hours');
    RxFixtures::onConsole($supervisor);

    expect(($this->rows)())->toBe([]);
    RxFixtures::post("/console/office/consults/{$this->consult->id}/close-for-doctor", ['reason' => 'The doctor is in hospital'])->assertStatus(409)->assertJsonPath('code', 'office_decides');
});

it('is closed to a doctor who is no supervisor', function (): void {
    RxFixtures::onConsole($this->doctor);

    $this->get('/console/office/unfinished')->assertForbidden();
});
