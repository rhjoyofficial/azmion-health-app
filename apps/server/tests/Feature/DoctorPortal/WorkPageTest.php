<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Support\RuleSnapshot;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApplyFixtures;
use Tests\Support\CallScene;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\RxFixtures;

uses(RefreshDatabase::class);

/* The workspace of one consult (plan-WP-19 decisions 4 and 5, FR-DPT-03): what each part gets before, while and after the two talk. */

beforeEach(function (): void {
    $this->withoutVite();
});

/** @return array<string, mixed> the props of the page */
function workProps(string $consultId): array
{
    return test()->get("/console/consults/{$consultId}/work")->assertOk()->viewData('page')['props'];
}

it('shows the call and the patient before the two have talked, and nothing to write yet', function (): void {
    $scene = CallScene::booked();
    OfficeFixtures::signIn($scene->doctorLogin, Surface::Console);
    DB::table('persons')->where('id', $scene->person->id)->update(['sex' => 'female']);
    $page = $this->get("/console/consults/{$scene->consultId}/work")->assertOk();
    $props = $page->viewData('page')['props'];
    $at = "/console/consults/{$scene->consultId}";

    expect($page->viewData('page')['component'])->toBe('console/work/consult')
        ->and($page->headers->get('Permissions-Policy'))->toBe('camera=(self), microphone=(self)')
        ->and($props['consult'])->toMatchArray(['id' => $scene->consultId, 'status' => 'waiting', 'closedForDoctor' => false,
            'patient' => ['name' => 'Rahima Begum', 'age' => 36, 'sex' => 'female'],
            'urls' => ['history' => "{$at}/history", 'notes' => "{$at}/notes", 'correct' => "{$at}/notes/correct", 'back' => "/console/bookings/{$scene->bookingId}",
                'templates' => '/console/templates', 'favourites' => '/console/favourites', 'ai' => "{$at}/work/ai", 'emergency' => null, 'incident' => "/console/incidents/new?consult={$scene->consultId}"]])
        ->and($props['call']['urls']['token'])->toBe("{$at}/call/token")
        ->and($props['writing'])->toBeNull()->and($props['notes'])->toBeNull()
        ->and(DB::table('access_logs')->where('person_id', $scene->person->id)->count())->toBe(1);
});

it('has all four parts after the call, and one line in the access log for the opening', function (): void {
    RxFixtures::bootWithRoles();
    [$consult] = RxFixtures::treating();
    RosterFixtures::consent($consult->doctor_id);
    // As it was sold: the page of the call names what comes back.
    $sold = DB::table('bookings')->where('id', $consult->booking_id);
    $sold->update(['rules' => json_encode(RuleSnapshot::now(app(SettingsService::class), (string) $sold->value('speciality_id'))->toArray())]);
    $props = workProps($consult->id);

    expect($props['consult']['status'])->toBe('ended')
        ->and($props['consult']['referral']['url'])->toBe("/console/consults/{$consult->id}/referral")
        ->and($props['call'])->not->toBeNull()
        ->and($props['writing']['actions']['save'])->toBe("/console/consults/{$consult->id}/prescription")
        ->and($props['notes'])->toMatchArray(['version' => null, 'mayWrite' => true, 'mayCorrect' => false])
        ->and(DB::table('access_logs')->where('person_id', $consult->person_id)->count())->toBe(1);
});

it('has no call any more once it is closed; a prescription may still come, and the notes can be corrected', function (): void {
    RxFixtures::bootWithRoles();
    [$consult] = RxFixtures::treating();
    RosterFixtures::consent($consult->doctor_id);
    RxFixtures::post("/console/consults/{$consult->id}/close", ['kind' => 'no_prescription', 'reason' => 'The talk was enough for her'])->assertOk();
    $props = workProps($consult->id);

    expect($props['call'])->toBeNull()->and($props['writing']['refusal'])->toBeNull()->and($props['notes'])->toMatchArray(['mayWrite' => false, 'mayCorrect' => true]);
});

it('leads to the own signed paper after the days of reading', function (): void {
    $clock = RxFixtures::bootWithRoles();
    RxFixtures::rules(['paracetamol']);
    [$consult, $doctor] = RxFixtures::treating();
    $paper = RxFixtures::signed($consult);
    $clock->advance('60 days');
    RxFixtures::freshLogin($doctor);

    $this->get("/console/consults/{$consult->id}/work")->assertRedirect("/console/prescriptions/{$paper->id}");
});

it('is there for the next doctor after a pass with first name and age alone, and with the record once the patient has said yes to them', function (): void {
    $scene = CallScene::booked();
    DB::table('persons')->where('id', $scene->person->id)->update(['sex' => 'female']);
    $next = RosterFixtures::doctor(['DUT'], 'Nasrin Jahan');
    $scene->passTo($next);
    $at = "/console/consults/{$scene->consultId}";
    app()->forgetScopedInstances();
    OfficeFixtures::signIn(RosterFixtures::login($next), Surface::Console);
    $props = workProps($scene->consultId);
    expect($props['consult']['patient'])->toBe(['name' => 'Rahima', 'age' => 36, 'sex' => null])
        ->and((string) json_encode($props['consult']))->not->toContain('Begum')
        ->and($props['consult']['urls']['history'])->toBeNull()
        ->and($props['call']['urls']['token'])->toBe("{$at}/call/token")
        ->and($props['writing'])->toBeNull()->and($props['notes'])->toBeNull();
    $this->getJson("{$at}/history")->assertNotFound();

    app(GiveBookingConsent::class)->handle($scene->patient, $scene->person->id, $scene->bookingId, 1, 'en');
    app()->forgetScopedInstances();
    $props = workProps($scene->consultId);
    expect($props['consult']['patient'])->toBe(['name' => 'Rahima Begum', 'age' => 36, 'sex' => 'female'])
        ->and($props['consult']['urls']['history'])->toBe("{$at}/history");
    $this->getJson("{$at}/history")->assertOk();
    // The first doctor has nothing here any more.
    OfficeFixtures::signIn($scene->doctorLogin->refresh(), Surface::Console);
    $this->get("{$at}/work")->assertNotFound();
});

it('is a 404 for everybody else', function (): void {
    RxFixtures::bootWithRoles();
    [$consult] = RxFixtures::treating();
    ApplyFixtures::signIn(ApplyFixtures::doctor());

    $this->get("/console/consults/{$consult->id}/work")->assertNotFound();
    $this->get('/console/consults/0199d8a0-0000-7000-8000-000000000000/work')->assertNotFound();
});
