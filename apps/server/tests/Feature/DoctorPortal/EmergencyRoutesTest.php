<?php

declare(strict_types=1);

use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Foundation\Models\EmergencyAccess;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Actions\Alerts\AcknowledgeAlert;
use App\Modules\Vault\Actions\Alerts\CallAfterAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AlertFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\FactorsFixtures;
use Tests\Support\FakeCallServer;
use Tests\Support\FakeSmsGateway;
use Tests\Support\MessageFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\PagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\QueueFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\VaultFixtures;

/* The doors of an emergency access over HTTP (plan-WP-19 decision 22): who may knock, the fresh second step, the limiter, and the four pages that lead there. */

const EMERGENCY_DOOR = '/console/emergency-access';

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = AlertFixtures::boot();
    FactorsFixtures::user(['ADM'], kind: 'staff');
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person);
    $this->ask = EMERGENCY_DOOR."/ask?place=critical_alert&place_id={$this->alert->id}";
    $this->fields = ['place' => 'critical_alert', 'place_id' => $this->alert->id, 'reason' => 'The patient fainted, I need the allergies now.'];
    $this->fresh = fn (bool $isFresh = true) => DB::table('device_sessions')->where('user_id', $this->doctor->id)->update(['step_up_at' => $isFresh ? $this->clock->now() : null]);
    $this->in = function (bool $isFresh = true): void {
        OfficeFixtures::signIn($this->doctor, Surface::Console);
        ($this->fresh)($isFresh);
    };
});

it('asks for the reason, and shows the record to the one who opened it, never kept in a browser', function (): void {
    ($this->in)();
    $page = $this->get($this->ask)->assertOk()->viewData('page');
    $contract = new PagesContract(['types/work-pages.d.ts', 'types/accounts-pages.d.ts', 'types/auth-pages.d.ts', 'kit/data/list-query.ts'], strict: true);
    expect($page['component'])->toBe('console/emergency/ask')
        ->and($page['props'])->toMatchArray(['place' => 'critical_alert', 'placeId' => $this->alert->id, 'minutes' => 30, 'reasonMin' => 20, 'openUrl' => EMERGENCY_DOOR])
        ->and($contract->mismatches('EmergencyAskPage', array_intersect_key($page['props'], $contract->membersOf('EmergencyAskPage'))))->toBe([])
        ->and((string) json_encode($page['props']))->not->toContain('Rahima');

    $this->post(EMERGENCY_DOOR, $this->fields)->assertStatus(303);
    $access = EmergencyAccess::query()->sole()->id;
    $at = EMERGENCY_DOOR."/{$access}";
    $shown = $this->get($at)->assertOk()->viewData('page');
    expect($shown['component'])->toBe('console/emergency/show')->and((string) json_encode($shown['props']))->not->toContain('Rahima')
        ->and($contract->mismatches('EmergencyShowPage', array_intersect_key($shown['props'], $contract->membersOf('EmergencyShowPage'))))->toBe([]);
    $answer = $this->getJson("{$at}/history")->assertOk()->assertJsonPath('profile.name', 'Rahima Begum');
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    // The question again leads to the open one.
    $this->get($this->ask)->assertRedirect($at);
});

it('opens nothing without a fresh second step, and says so', function (): void {
    ($this->in)(false);

    $this->postJson(EMERGENCY_DOOR, $this->fields)->assertForbidden()->assertJson(['code' => 'step_up_required']);
    expect(EmergencyAccess::query()->count())->toBe(0);
});

it('is no door for anybody but the doctors of a shift', function (Closure $login, Surface $surface): void {
    $who = $login->call($this);
    ($this->in)();
    $this->post(EMERGENCY_DOOR, $this->fields)->assertStatus(303);
    $at = EMERGENCY_DOOR.'/'.EmergencyAccess::query()->sole()->id;
    $paper = VaultFixtures::item($this->person)->id;
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();
    OfficeFixtures::signIn($who, $surface);
    DB::table('device_sessions')->where('user_id', $who->id)->update(['step_up_at' => $this->clock->now()]);

    foreach ([$this->ask, $at, "{$at}/history", "{$at}/history/papers", "{$at}/history/papers/{$paper}"] as $url) {
        expect($this->get($url)->status())->toBeIn([302, 303, 403, 404], $url);
    }
    expect($this->post(EMERGENCY_DOOR, $this->fields)->status())->toBeIn([302, 303, 403, 404])
        ->and(EmergencyAccess::query()->count())->toBe(1)
        ->and(DB::table('access_logs')->where('user_id', $who->id)->count())->toBe(0);
})->with([
    'a doctor who is on no shift' => [fn () => RosterFixtures::login(RosterFixtures::doctor(['DUT'], 'Off Duty')), Surface::Console],
    'a doctor with own patients only' => [fn () => RosterFixtures::login(RosterFixtures::doctor([], 'Own Patients')), Surface::Console],
    'an admin' => [fn () => OfficeFixtures::office(['ADM']), Surface::Admin],
    'the medical lead' => [fn () => OfficeFixtures::office(['ML']), Surface::Admin],
    'the office' => [fn () => OfficeFixtures::office(['OPS']), Surface::Admin],
    'the patient' => [fn () => $this->user, Surface::PatientWeb],
]);

it('sends a visitor to the sign-in', function (): void {
    $this->get($this->ask)->assertRedirect();
    $this->postJson(EMERGENCY_DOOR, $this->fields)->assertUnauthorized();
    expect(EmergencyAccess::query()->count())->toBe(0);
});

it('takes no unknown place and no id that is none', function (array $wrong): void {
    ($this->in)();
    $this->postJson(EMERGENCY_DOOR, [...$this->fields, ...$wrong])->assertStatus(422);
    expect(EmergencyAccess::query()->count())->toBe(0);
})->with([[['place' => 'booking']], [['place_id' => '1']], [['place_id' => null]]]);

it('stops a login that tries one after the other', function (): void {
    MessageFixtures::setting('rate_limits.emergency_access', [2, 60]);
    ($this->in)();
    $try = fn (): int => $this->postJson(EMERGENCY_DOOR, [...$this->fields, 'place_id' => (string) Str::uuid7()])->status();

    expect([$try(), $try(), $try()])->toBe([404, 404, 429]);
});

// ---- the pages that lead there ----

it('leads there from an open danger value', function (): void {
    ($this->in)();
    $url = fn (): ?string => $this->get("/console/critical-alerts/{$this->alert->id}")->assertOk()->viewData('page')['props']['emergencyUrl'];
    expect($url())->toBe($this->ask);
    $this->get($url())->assertOk();
});

it('leads there from a chat that this doctor holds', function (): void {
    $chat = DoctorChat::factory()->create(['person_id' => $this->person->id])->id;
    ($this->in)();
    $this->postJson("/console/chats/{$chat}/claim")->assertOk();
    $url = $this->get("/console/chats/{$chat}")->assertOk()->viewData('page')['props']['chat']['urls']['emergency'];

    expect($url)->toBe(EMERGENCY_DOOR."/ask?place=doctor_chat&place_id={$chat}");
    $this->get($url)->assertOk();
});

it('leads there from a consult whose record is not open, and from no other', function (): void {
    $booking = QueueFixtures::taken(QueueFixtures::inLine(), Doctor::query()->findOrFail(AlertFixtures::doctorId($this->doctor)));
    $consult = (string) DB::table('consults')->where('booking_id', $booking->id)->value('id');
    ($this->in)();
    $urls = function () use (&$consult): array {
        return $this->get("/console/consults/{$consult}/work")->assertOk()->viewData('page')['props']['consult']['urls'];
    };
    expect($urls()['history'])->not->toBeNull()->and($urls()['emergency'])->toBeNull();

    // The call after a danger value: the patient has not chosen this doctor and has said no yes, so there is something to ask for.
    FakeCallServer::bind();
    FakeSmsGateway::bind();
    MessageFixtures::setting('calls.enabled', true);
    app()->forgetScopedInstances();
    app(AcknowledgeAlert::class)->handle($this->doctor, $this->alert->id);
    $consult = app(CallAfterAlert::class)->handle($this->doctor, $this->alert->id);
    ($this->in)();
    expect($urls()['history'])->toBeNull()->and($urls()['emergency'])->toBe(EMERGENCY_DOOR."/ask?place=consult&place_id={$consult}");
});

it('leads the supervisor there from each patient of the line', function (): void {
    $entry = QueueFixtures::entry(QueueFixtures::inLine());
    $this->doctor = DutyFixtures::leader($this->shift);
    ($this->in)();
    $rows = $this->get('/console/duty/queue')->assertOk()->viewData('page')['props']['rows'];

    expect(array_column($rows, 'emergencyUrl'))->toBe([EMERGENCY_DOOR."/ask?place=queue_entry&place_id={$entry->id}"]);
    $this->get($rows[0]['emergencyUrl'])->assertOk();
});
