<?php

declare(strict_types=1);

use App\Core\Http\Middleware\Idempotency;
use App\Core\Http\PublicUrl;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Http\Controllers\Api\DutyController;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorConsentRecord;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;

/*
 * DC-18 through its addresses, and its twins for the app (plan-WP-11 routes, decisions 42 and 43, reviews R9 and M4;
 * group E1): a doctor reads the own shifts and one name; a supervisor learns that a doctor cannot come, never why or when.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
});

function wp11e1_asDoctor(Doctor $doctor): void
{
    $user = RosterFixtures::login($doctor);
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
}

/** @return array<string, mixed> */
function wp11e1_shifts(string $query = '?week=2027-01-11'): array
{
    $response = test()->withHeaders(SettingsFixtures::inertia())->get('/console/shifts'.$query)->assertOk();
    test()->flushHeaders();
    // The page's own props: what every page is sent (HandleInertiaRequests) is not in its type.
    expect($response->json('component'))->toBe('console/shifts/index')
        ->and(DoctorsPagesContract::mismatches('console/shifts/index', $own = array_diff_key($response->json('props'), array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson']))))->toBe([]);

    return $own;
}

it('shows a duty doctor the own published shifts and the name of the supervisor only', function (): void {
    $mine = RosterFixtures::live($this->boss, [$this->duty, $this->other]);
    RosterFixtures::draft($this->boss, [$this->duty], '2027-01-16 08:00', '2027-01-16 12:00');
    RosterFixtures::live($this->boss, [$this->other], '2027-01-16 14:00', '2027-01-16 18:00');
    wp11e1_asDoctor($this->duty);

    $page = wp11e1_shifts();
    expect($page['shifts'])->toHaveCount(1)
        ->and($page['shifts'][0]['shift']['id'])->toBe($mine->id)
        ->and($page['shifts'][0])->toMatchArray(['myRole' => 'duty_doctor', 'supervisorName' => 'Dr. Boss', 'swapRequest' => null, 'requestSwapUrl' => PublicUrl::to("/console/shifts/{$mine->id}/swap-requests")])
        ->and($page['supervised'])->toBe([])
        ->and($page['seatChoices'])->toBe([])
        // Who can take the seat: names and roles, the reader never.
        ->and($page['colleagues'])->toBe([['doctorId' => $this->other->id, 'name' => 'Dr. Other', 'roles' => ['duty_doctor']]])
        ->and(json_encode($page['shifts']))->not->toContain('Other');
});

it('has the seats of the own shift for its supervisor, never a way to take the own seat', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    wp11e1_asDoctor($this->boss);

    $page = wp11e1_shifts();
    expect($page['supervised'])->toHaveCount(1)
        ->and($page['supervised'][0]['version'])->toBe(RosterFixtures::version($shift))
        ->and(array_column($page['supervised'][0]['seats'], 'doctorName'))->toBe(['Dr. Boss', 'Dr. Duty'])
        ->and($page['supervised'][0]['seats'][0]['removeUrl'])->toBeNull()
        ->and($page['supervised'][0]['seats'][1]['removeUrl'])->not->toBeNull()
        ->and(array_column($page['seatChoices'], 'name'))->toBe(['Dr. Duty', 'Dr. Other'])
        ->and($page['shifts'][0]['supervisorName'])->toBeNull();
});

it('is not there for a doctor who has nothing to do with duty', function (): void {
    wp11e1_asDoctor(RosterFixtures::doctor([], 'Plain'));

    $this->get('/console/shifts')->assertNotFound();
    $this->postJson('/console/duty/status', ['status' => 'available'])->assertForbidden();
});

it('lets a supervisor add and take off a duty doctor, and nothing more', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    wp11e1_asDoctor($this->boss);
    $url = "/console/shifts/{$shift->id}/members";

    $this->postJson($url, ['doctor_id' => $this->other->id, 'role' => 'supervisor', 'version' => RosterFixtures::version($shift)])->assertUnprocessable();
    $this->postJson($url, ['doctor_id' => $this->other->id, 'role' => 'duty_doctor'])->assertStatus(409);
    $this->post($url, ['doctor_id' => $this->other->id, 'role' => 'duty_doctor', 'version' => RosterFixtures::version($shift)])->assertStatus(303)->assertSessionHasNoErrors();
    $seat = RosterFixtures::seat($shift, $this->other);
    expect($seat)->not->toBeNull();

    $this->delete("{$url}/{$seat->id}", ['version' => RosterFixtures::version($shift)])->assertStatus(303)->assertSessionHasNoErrors();
    expect(RosterFixtures::seat($shift, $this->other))->toBeNull();
    $own = RosterFixtures::seat($shift, $this->boss);
    $this->deleteJson("{$url}/{$own->id}", ['version' => RosterFixtures::version($shift)])->assertForbidden();
});

it('answers a shift of somebody else like one that does not exist, whatever is sent', function (): void {
    $strange = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Second boss'), [$this->duty]);
    $draft = RosterFixtures::draft($this->boss, []);
    $seat = RosterFixtures::seat($strange, $this->duty);
    wp11e1_asDoctor($this->boss);

    foreach ([$strange->id, $draft->id, '01900000-0000-7000-8000-000000000000'] as $id) {
        $this->postJson("/console/shifts/{$id}/members", [])->assertNotFound();
        $this->postJson("/console/shifts/{$id}/members", ['doctor_id' => $this->other->id, 'role' => 'duty_doctor'])->assertNotFound();
        $this->deleteJson("/console/shifts/{$id}/members/{$seat->id}")->assertNotFound();
    }
});

it('tells a supervisor only that a doctor cannot come, never the patients or the times', function (string $why): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    if ($why === 'slot_clash') {
        CalendarFixtures::everyDay($this->other->id, '09:00', '11:00');
        DB::transaction(fn () => app(ReconcileSlots::class)->handle($this->other->id));
        CalendarFixtures::book(CalendarFixtures::slotAt($this->other->id, '2027-01-17 09:30'));
    } elseif ($why === 'shift_overlap') {
        RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Second boss'), [$this->other], '2027-01-17 10:00', '2027-01-17 14:00');
    } else {
        DB::table('doctors')->where('id', $this->other->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    }
    wp11e1_asDoctor($this->boss);

    $body = ['doctor_id' => $this->other->id, 'role' => 'duty_doctor', 'version' => RosterFixtures::version($shift)];
    $json = $this->postJson("/console/shifts/{$shift->id}/members", $body)->assertUnprocessable();
    expect($json->json('code'))->toBe($why === 'suspended' ? 'doctor_not_available' : $why)
        ->and($json->json())->not->toHaveKeys(['times', 'doctorId'])
        ->and($json->getContent())->not->toContain('09:30')->not->toContain('2027-01-17');

    $page = $this->withHeaders(SettingsFixtures::inertia('http://localhost/console/shifts?week=2027-01-11'))->followingRedirects()->post("/console/shifts/{$shift->id}/members", $body);
    expect($page->json('props.errors.doctor_id'))->toBeString()
        ->and($page->json('flash.rosterRefused'))->toBeNull();
})->with(['slot_clash', 'shift_overlap', 'suspended']);

describe('the duty switch', function (): void {
    beforeEach(function (): void {
        $this->shift = RosterFixtures::live($this->boss, [$this->duty], '2027-01-15 11:00', '2027-01-15 18:00');
    });

    it('is on for a doctor on a running shift and moves the seat', function (): void {
        wp11e1_asDoctor($this->duty);
        expect(wp11e1_shifts()['duty'])->toMatchArray(['isOnShift' => true, 'availability' => 'off', 'blockedBy' => null]);

        foreach (['available' => 'available', 'break' => 'away', 'off' => 'off'] as $word => $availability) {
            $this->post('/console/duty/status', ['status' => $word])->assertStatus(303)->assertSessionHasNoErrors();
            expect(wp11e1_shifts()['duty']['availability'])->toBe($availability);
        }
        $this->postJson('/console/duty/status', ['status' => 'busy'])->assertUnprocessable();
    });

    it('is off without a running shift, without the new consent and in a consultation', function (): void {
        wp11e1_asDoctor($this->other);
        expect(wp11e1_shifts()['duty'])->toBe(['isOnShift' => false, 'shiftEndsAt' => null, 'availability' => null, 'blockedBy' => 'not_on_shift', 'setUrl' => null]);
        $this->postJson('/console/duty/status', ['status' => 'available'])->assertStatus(409)->assertJsonPath('code', 'not_on_shift');

        wp11e1_asDoctor($this->duty);
        $this->post('/console/duty/status', ['status' => 'available']);
        $seat = RosterFixtures::seat($this->shift, $this->duty);
        app(DutyAvailabilityPort::class)->markBusy($seat->id);
        expect(wp11e1_shifts()['duty']['blockedBy'])->toBe('in_consult');

        DoctorConsentRecord::factory()->create(['doctor_id' => $this->boss->id, 'action' => 'withdrawn', 'recorded_at' => $this->clock->now()]);
        wp11e1_asDoctor($this->boss);
        $page = wp11e1_shifts();
        expect($page['duty']['blockedBy'])->toBe('doctor_consent_required')
            ->and($page['duty']['setUrl'])->toBeNull()
            ->and($page['consentDueUrl'])->toEndWith('/console/consent/doctor');
    });

    it('forgets the shift the minute it ends, also when the tick stands still', function (): void {
        wp11e1_asDoctor($this->duty);
        $this->post('/console/duty/status', ['status' => 'available']);
        $this->clock->set('2027-01-15 12:00:00');
        wp11e1_asDoctor($this->duty);

        expect(wp11e1_shifts()['duty']['isOnShift'])->toBeFalse();
    });
});

describe('the app', function (): void {
    beforeEach(function (): void {
        // The lead writes these two lines into api-doctor.php (hand-off of E1); the same words here until then.
        if (! Route::has('api.doctor.shifts')) {
            $app = ['api', 'auth:sanctum', 'token-fresh', CheckAbilities::class.':app:doctor'];
            Route::middleware([...$app, 'can:viewOwn,'.DutyShift::class, 'throttle:api'])->get('api/v1/doctor/me/shifts', [DutyController::class, 'shifts'])->name('api.doctor.shifts');
            Route::middleware([...$app, 'can:'.PermissionKeys::DUTY_STATUS_SET_OWN, Idempotency::class, 'throttle:api'])->post('api/v1/duty/status', [DutyController::class, 'status'])->name('api.doctor.duty.status');
        }
        $this->shift = RosterFixtures::live($this->boss, [$this->duty, $this->other], '2027-01-15 11:00', '2027-01-15 18:00');
    });

    it('reads the own shifts of a week and sets the switch once for one key', function (): void {
        [$token] = FlowsFixtures::appToken(RosterFixtures::login($this->duty), Surface::DoctorApp);

        $answer = $this->withToken($token)->getJson('/api/v1/doctor/me/shifts?week=2027-01-11')->assertOk();
        expect($answer->json('data.shifts'))->toHaveCount(1)
            ->and($answer->json('data.shifts.0.supervisorName'))->toBe('Dr. Boss')
            ->and($answer->json('data.duty.isOnShift'))->toBeTrue()
            ->and($answer->getContent())->not->toContain('Other')->not->toContain('/console/');

        app('auth')->forgetGuards(); // every call of the app is a new process
        $key = ['Idempotency-Key' => '6f1c1f0e-4f39-4d8b-9a55-0a4cfa0d1b11'];
        $this->withToken($token)->postJson('/api/v1/duty/status', ['status' => 'available'], $key)->assertOk()->assertJsonPath('data.availability', 'available');
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/duty/status', ['status' => 'available'], $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        expect(AccessFixtures::audits('duty_status.changed'))->toHaveCount(1);
    });

    it('is closed for the token of a patient app', function (): void {
        $this->withToken(FlowsFixtures::bareToken(RosterFixtures::login($this->duty), ['app:patient']))->getJson('/api/v1/doctor/me/shifts')->assertForbidden();
    });
});
