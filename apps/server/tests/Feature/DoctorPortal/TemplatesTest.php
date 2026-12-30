<?php

declare(strict_types=1);

use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\DoctorPortal\Models\DoctorTemplate;
use App\Modules\DoctorPortal\Support\OwnShelf;
use App\Modules\Prescriptions\Models\Medicine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApplyFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* Templates and favourites of a doctor (plan-WP-19 decision 10, FR-DPT-04): own words for the next patient, and nothing of the last one. */

beforeEach(function (): void {
    $this->withoutVite();
    RxFixtures::bootWithRoles();
    [$this->consult, $this->login] = RxFixtures::treating();
    $this->doctorId = $this->consult->doctor_id;
    $this->keep = fn (array $over = []) => $this->postJson('/console/templates', [...[
        'kind' => 'prescription', 'name' => 'Fever of a grown-up', 'lines' => [RxFixtures::lineInput('paracetamol', ['name' => 'PARATEST'])],
        'adviceBn' => 'পানি পান করুন', 'tests' => [['name' => 'CBC']],
    ], ...$over]);
});

it('keeps the medicines, the advice and the tests, and nothing of the patient', function (): void {
    ($this->keep)(['diagnosis' => 'Dengue of Rahima', 'facts' => ['age_years' => 40], 'patientName' => 'Rahima Begum',
        'lines' => [RxFixtures::lineInput('paracetamol', ['name' => 'PARATEST', 'priorPaperId' => (string) Str::uuid7(), 'priorPaperSeen' => true, 'patient' => 'Rahima'])]])->assertCreated();
    $body = (string) DB::table('doctor_templates')->value('body');

    expect($body)->not->toContain('Rahima')->not->toContain('Dengue')->not->toContain('priorPaper')->not->toContain('age_years')
        ->and(array_keys((array) json_decode($body, true)))->toEqualCanonicalizing(['lines', 'adviceBn', 'tests']);
});

it('gives the lines with the names of the list and not the typed one, counts the use, and SaveDraft takes them as if typed', function (): void {
    RxFixtures::rules(['paracetamol']);
    $id = ($this->keep)()->json('id');
    $brand = mb_strtoupper(Medicine::query()->sole()->brand_name);
    $taken = $this->postJson("/console/templates/{$id}/take")->assertOk()->json();
    $line = [...$taken['lines'][0], 'contentIds' => array_column($taken['lines'][0]['contents'], 'id')];

    expect($taken)->toMatchArray(['kind' => 'prescription', 'gone' => [], 'adviceBn' => 'পানি পান করুন', 'tests' => [['name' => 'CBC']], 'note' => null])
        ->and($line)->toMatchArray(['name' => $brand, 'morning' => '1', 'days' => 5, 'sentence' => null])
        ->and(DoctorTemplate::query()->value('use_count'))->toBe(1)
        ->and(DB::table('prescription_items')->count())->toBe(0);
    RxFixtures::save($this->consult, [$line])->assertOk()->assertJsonPath('lines.0.name', $brand);
});

it('does not bring a medicine that has left the list, or one that is never written by telemedicine, and names it', function (string $how): void {
    $first = RxFixtures::lineInput('paracetamol', ['key' => 'a', 'name' => 'PARATEST']);
    $id = ($this->keep)(['lines' => [$first, RxFixtures::lineInput('cetirizine', ['key' => 'b', 'name' => 'CETITEST', 'continuesKey' => 'a'])]])->json('id');
    $how === 'gone' ? Medicine::query()->whereKey($first['medicineId'])->update(['is_active' => false])
        : DB::table('ingredients')->whereIn('id', DB::table('medicine_ingredients')->select('ingredient_id')->where('medicine_id', $first['medicineId']))->update(['never_remote' => true, 'never_remote_source' => 'A sample source']);
    $taken = $this->postJson("/console/templates/{$id}/take")->assertOk()->json();

    expect($taken['gone'])->toBe(['PARATEST'])
        ->and(array_column($taken['lines'], 'key'))->toBe(['b'])
        ->and($taken['lines'][0]['continuesKey'])->toBeNull();
})->with(['gone', 'never']);

it('replaces one of the same name only when told to', function (): void {
    $id = ($this->keep)()->json('id');
    ($this->keep)()->assertStatus(422)->assertJsonPath('code', 'name_taken');
    ($this->keep)(['adviceBn' => 'বিশ্রাম নিন', 'replaces' => true])->assertCreated()->assertJsonPath('id', $id);

    expect(DoctorTemplate::query()->count())->toBe(1)
        ->and(DoctorTemplate::query()->sole()->body['adviceBn'])->toBe('বিশ্রাম নিন');
});

it('keeps each kind with what belongs to it, and refuses an empty one', function (): void {
    ($this->keep)(['kind' => 'note', 'name' => 'Check-up', 'note' => ['subjective' => 'No complaint', 'plan' => 'Come again']])->assertCreated();
    ($this->keep)(['kind' => 'test_set', 'name' => 'Sugar'])->assertCreated();

    expect(DoctorTemplate::query()->where('kind', 'note')->sole()->body)->toEqualCanonicalizing(['note' => ['subjective' => 'No complaint', 'objective' => '', 'assessment' => '', 'plan' => 'Come again']])
        ->and(array_keys(DoctorTemplate::query()->where('kind', 'test_set')->sole()->body))->toBe(['tests']);
    ($this->keep)(['kind' => 'prescription', 'name' => 'Empty', 'lines' => []])->assertStatus(422);
    ($this->keep)(['kind' => 'test_set', 'name' => 'Empty', 'tests' => []])->assertStatus(422);
    ($this->keep)(['kind' => 'advice', 'name' => 'Empty', 'adviceBn' => null])->assertStatus(422);
    ($this->keep)(['kind' => 'diagnosis', 'name' => 'Other'])->assertStatus(422);
});

it('shows only the own ones, the most used first, and every other id is a 404', function (): void {
    DoctorTemplate::factory()->create(['doctor_id' => $this->doctorId, 'name' => 'B', 'use_count' => 1]);
    DoctorTemplate::factory()->create(['doctor_id' => $this->doctorId, 'name' => 'A', 'use_count' => 7]);
    $foreign = DoctorTemplate::factory()->create();
    $favourite = DoctorFavourite::factory()->create();

    expect(array_column($this->getJson('/console/templates/mine')->assertOk()->json('templates'), 'name'))->toBe(['A', 'B']);
    $this->postJson("/console/templates/{$foreign->id}/take")->assertNotFound();
    $this->putJson("/console/templates/{$foreign->id}", ['name' => 'Mine'])->assertNotFound();
    $this->deleteJson("/console/templates/{$foreign->id}")->assertOk();
    $this->deleteJson("/console/favourites/{$favourite->id}")->assertOk();

    expect(DoctorTemplate::query()->whereKey($foreign->id)->value('use_count'))->toBe(0)
        ->and(DoctorFavourite::query()->whereKey($favourite->id)->exists())->toBeTrue();
});

it('renames and deletes an own one', function (): void {
    $id = ($this->keep)()->json('id');
    ($this->keep)(['name' => 'Cough'])->assertCreated();
    $this->putJson("/console/templates/{$id}", ['name' => 'Cough'])->assertStatus(422)->assertJsonPath('code', 'name_taken');
    $this->putJson("/console/templates/{$id}", ['name' => 'Fever'])->assertOk();
    $this->deleteJson("/console/templates/{$id}")->assertOk();

    expect(DoctorTemplate::query()->pluck('name')->all())->toBe(['Cough']);
});

it('keeps a favourite once, with the newest dose, and tells when its medicine has left the list', function (): void {
    $medicine = Medicine::factory()->create(['generic_name' => 'paracetamol']);
    $keep = fn (array $over = []) => $this->putJson('/console/favourites', ['medicineId' => $medicine->id, 'marks' => '1-0-1', 'food' => 'after_food', 'days' => 5, ...$over]);
    $keep()->assertOk();
    $keep(['marks' => '0.5-0-0.5', 'food' => 'before_food', 'foodMinutes' => 30])->assertOk();
    $keep(['food' => 'with_food', 'foodMinutes' => 30])->assertStatus(422);
    $row = $this->getJson('/console/templates/mine')->json('favourites.0');
    $medicine->update(['is_active' => false]);

    expect($row)->toMatchArray(['name' => mb_strtoupper($medicine->brand_name), 'marks' => '0.5-0-0.5', 'food' => 'before_food', 'foodMinutes' => 30, 'days' => 5])
        ->and($row['medicine']['id'])->toBe($medicine->id)
        ->and($this->getJson('/console/templates/mine')->json('favourites'))->toHaveCount(1)
        ->and($this->getJson('/console/templates/mine')->json('favourites.0.medicine'))->toBeNull();
    $keep()->assertStatus(422)->assertJsonPath('code', 'medicine_gone');
});

it('has an end', function (): void {
    DoctorTemplate::factory()->count(OwnShelf::TEMPLATES)->create(['doctor_id' => $this->doctorId]);
    ($this->keep)()->assertStatus(422)->assertJsonPath('code', 'shelf_full');
});

it('is closed to a doctor who is suspended, and to a login without the right', function (): void {
    DB::table('doctors')->where('id', $this->doctorId)->update(['status' => 'suspended', 'is_bookable' => false]);
    $this->getJson('/console/templates/mine')->assertNotFound();
    ApplyFixtures::signIn(ApplyFixtures::applicant());
    $this->getJson('/console/templates/mine')->assertForbidden();
});
