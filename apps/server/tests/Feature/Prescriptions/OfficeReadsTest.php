<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\Support\AccessFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

/*
 * The office reads a signed prescription (plan-WP-17 decision 20 and "Routes"): the medical lead in the admin area, a supervisor on the
 * console, because a supervisor is a doctor. Both with a written reason, and the reading stands in the access log of the patient before a
 * word is given out.
 */

beforeEach(function (): void {
    $this->withoutVite(); // no build is needed: here the props are what counts
    $this->clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    $this->prescription = RxFixtures::signed($this->consult);
    $this->url = fn (string $role): string => ($role === 'SUP' ? '/console/office' : '/admin')."/prescriptions/{$this->prescription->id}";
    $this->reader = fn (string $role): User => $role === 'SUP' ? RxFixtures::supervisor(stepUp: false) : AccessFixtures::actor([$role], stepUp: false);
    $this->reads = fn (): int => DB::table('access_logs')->where('person_id', $this->consult->person_id)->where('basis', 'staff_permission')->count();
    $this->why = ['reason' => 'The patient complains about the dose'];
});

it('shows only the number until a reason is written', function (string $role, string $component, bool $mayCancel): void {
    ($this->reader)($role);
    $url = ($this->url)($role);
    $this->get($url)->assertInertia(fn (Page $page) => $page->component($component)->where('number', $this->prescription->number)
        ->where('actions.read', PublicUrl::to("{$url}/read"))->where('actions.cancel', $mayCancel ? PublicUrl::to("{$url}/cancel") : null)->missing('versions'));
    $this->postJson("{$url}/read", ['reason' => 'why'])->assertStatus(422);
    expect(($this->reads)())->toBe(0);
})->with(['a supervisor' => ['SUP', 'console/office/prescription', false], 'the medical lead' => ['ML', 'admin/prescriptions/show', true]]);

it('gives both signed parts for a reason, and writes down who read and why, each time', function (string $role): void {
    $reader = ($this->reader)($role);
    $answer = $this->postJson(($this->url)($role).'/read', $this->why)->assertOk();
    $this->postJson(($this->url)($role).'/read', $this->why)->assertOk();

    expect($answer->json('versions'))->toHaveCount(1)
        ->and($answer->json('versions.0.words.diagnosis'))->toBe('Fever')
        ->and($answer->json('versions.0.record.facts'))->toHaveKeys(['allergies', 'pregnancy', 'weight'])
        ->and(($this->reads)())->toBe(2)
        ->and(DB::table('access_logs')->where('basis', 'staff_permission')->distinct()->pluck('user_id')->all())->toBe([$reader->id])
        ->and(DB::table('audit_logs')->where('action', 'prescription.read_by_office')->where('subject_id', $this->prescription->id)->pluck('actor_user_id')->all())
        ->toBe([$reader->id, $reader->id]);
})->with(['SUP', 'ML']);

it('is closed to everybody else in the admin area, also to who may read in a consult', function (string $role): void {
    ($this->reader)($role);
    $this->get(($this->url)($role))->assertForbidden();
    $this->postJson(($this->url)($role).'/read', $this->why)->assertForbidden();
    expect(($this->reads)())->toBe(0);
})->with(['ADM', 'OPS', 'HW', 'FIN', 'CE']);

it('is closed on the console to every doctor who is no supervisor, also to the one who signed', function (Closure $who): void {
    RxFixtures::onConsole($who->call($this));
    $this->get(($this->url)('SUP'))->assertForbidden();
    $this->postJson(($this->url)('SUP').'/read', $this->why)->assertForbidden();
    expect(($this->reads)())->toBe(0);
})->with([
    'the one who signed' => [fn (): User => $this->doctor],
    'a duty doctor' => [fn (): User => RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Duty'))],
    'a supervisor who is no approved doctor any more' => [function (): User {
        $boss = RosterFixtures::doctor(['SUP'], 'Former boss');
        Doctor::query()->whereKey($boss->id)->update(['status' => 'suspended', 'is_bookable' => false]);

        return RosterFixtures::login($boss);
    }],
]);

it('has one door for each: nobody comes in by the door of the other', function (): void {
    ($this->reader)('SUP');
    $this->postJson(($this->url)('ML').'/read', $this->why)->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    ($this->reader)('ML');
    $this->postJson(($this->url)('SUP').'/read', $this->why)->assertForbidden()->assertJsonPath('code', 'wrong_surface');
    expect(($this->reads)())->toBe(0);
});

it('never shows a draft', function (string $role): void {
    [$other] = RxFixtures::writing();
    $draft = RxFixtures::save($other, [RxFixtures::lineInput()])->assertOk()->json('prescriptionId');
    ($this->reader)($role);
    $url = str_replace($this->prescription->id, $draft, ($this->url)($role));
    $this->get($url)->assertNotFound();
    $this->postJson("{$url}/read", $this->why)->assertStatus(409);
})->with(['SUP', 'ML']);
