<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Vault\Models\CriticalAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AlertFixtures;
use Tests\Support\DutyFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\ShareFixtures;
use Tests\Support\VaultPagesContract;

/* plan-WP-18 decisions 31 to 34 and 38: the desk of the alerts on the console and in the doctor app. */

const DAP_DESK = '/console/critical-alerts';

beforeEach(function (): void {
    $this->clock = AlertFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient('Rahima Begum');
    [$this->shift, $this->doctor] = AlertFixtures::duty();
    $this->alert = AlertFixtures::danger($this->user, $this->person, '31.25');
    $this->props = fn (User $who, string $url): array => json_decode((string) json_encode(ShareFixtures::console($who, $url)->assertOk()->viewData('page')), true)['props'];
    $this->page = function (User $who, string $component, string $url): array {
        $fields = array_flip(array_keys(VaultPagesContract::fields(VaultPagesContract::components()[$component])));

        return array_intersect_key(($this->props)($who, $url), $fields);
    };
    $this->post = function (User $who, string $url, array $data = []): TestResponse {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();

        return $this->actingAs($who)->withSession(FlowsFixtures::webSession($who, Surface::Console))
            ->post($url, $data, ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'referer' => url(DAP_DESK."/{$this->alert->id}")]);
    };
    $this->api = function (User $who, string $method, string $path = '', array $data = []): TestResponse {
        app('auth')->forgetGuards();
        [$token] = FlowsFixtures::appToken($who, Surface::DoctorApp);

        return PeopleFixtures::api($method, '/api/v1/duty/critical-alerts'.$path, $data, ['Authorization' => 'Bearer '.$token, 'Accept-Language' => 'en']);
    };
    $this->one = DAP_DESK."/{$this->alert->id}";
});

it('lists what waits, without a name, a number or an id of the person', function (): void {
    $this->clock->advance('4 minutes');
    $props = ($this->page)($this->doctor, 'console/critical-alerts/index', DAP_DESK);
    $app = ($this->api)($this->doctor, 'GET')->assertOk();

    expect(VaultPagesContract::mismatchesFor('console/critical-alerts/index', $props, ownSide: false))->toBe([])
        ->and($props)->toMatchArray(['tab' => 'open', 'nextUrl' => null, 'isOnDuty' => true])
        ->and($props['alerts'])->toHaveCount(1)
        ->and($props['alerts'][0])->toMatchArray(['name' => 'রক্তে সুগার', 'state' => 'waiting', 'secondsLeft' => 660, 'isNobodyTold' => false, 'url' => $this->one])
        ->and((string) json_encode([$props['alerts'], $app->json('data')]))->not->toContain('Rahima', '31.25', $this->person->id)
        ->and($app->json('data.0'))->toMatchArray(['id' => $this->alert->id, 'name_en' => 'Blood sugar', 'state' => 'waiting', 'seconds_left' => 660]);
    expect(DB::table('access_logs')->where('person_id', $this->person->id)->count())->toBe(0);
});

it('opens an alert with what a doctor needs, writes the look down, and has no way to the record', function (): void {
    $props = ($this->page)($this->doctor, 'console/critical-alerts/show', $this->one);

    expect(VaultPagesContract::mismatchesFor('console/critical-alerts/show', $props, ownSide: false))->toBe([])
        ->and($props['person'])->toMatchArray(['name' => 'Rahima Begum', 'age' => 36])
        ->and($props['value'])->toMatchArray(['name' => 'রক্তে সুগার', 'number' => '31.25', 'unit' => 'mmol/L', 'isFromReport' => false])
        ->and($props['limits'])->toBe(['low' => '3', 'high' => '20'])
        ->and([$props['acknowledgeUrl'], $props['takeOverUrl'], $props['outcomeUrl'], $props['numberUrl']])->toBe(["{$this->one}/acknowledge", null, null, null])
        ->and((string) json_encode($props))->not->toContain($this->person->id, '/vault', substr((string) $this->user->phone_enc, -10))
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->where('user_id', $this->doctor->id)->value('basis'))->toBe('staff_permission');
});

it('goes from the first look to the last word on the console', function (): void {
    ($this->post)($this->doctor, "{$this->one}/acknowledge")->assertStatus(303)->assertRedirect($this->one);
    $mine = ($this->page)($this->doctor, 'console/critical-alerts/show', $this->one);
    $phone = ($this->post)($this->doctor, "{$this->one}/phone")->assertOk();
    ($this->post)($this->doctor, "{$this->one}/outcome", ['outcome' => 'not_reached'])->assertStatus(303)->assertRedirect($this->one);
    ($this->post)($this->doctor, "{$this->one}/outcome", ['outcome' => 'contacted_patient', 'note' => 'Goes to hospital'])->assertStatus(303)->assertRedirect(DAP_DESK);
    $closed = ($this->page)($this->doctor, 'console/critical-alerts/index', DAP_DESK.'?tab=closed');

    expect([$mine['holder']['isYou'], $mine['outcomeUrl'], $mine['numberUrl'], $mine['acknowledgeUrl']])->toBe([true, "{$this->one}/outcome", "{$this->one}/phone", null])
        ->and(VaultPagesContract::typeMismatches('DutyAlertNumber', $phone->json()))->toBe([])
        ->and($phone->json('data.isOwn'))->toBeTrue()
        ->and($phone->headers->get('Cache-Control'))->toContain('no-store')
        ->and(array_column($closed['alerts'], 'state'))->toBe(['closed'])
        ->and(($this->page)($this->doctor, 'console/critical-alerts/index', DAP_DESK)['alerts'])->toBe([])
        ->and(array_column(($this->page)($this->doctor, 'console/critical-alerts/show', $this->one)['outcomes'], 'outcome'))->toBe(['not_reached', 'contacted_patient']);
});

it('says to the second doctor who was first, and lets nobody but the holder see the number', function (): void {
    $second = AlertFixtures::also($this->shift);
    ($this->post)($this->doctor, "{$this->one}/acknowledge");
    $refused = ($this->post)($second, "{$this->one}/acknowledge");

    expect(implode(' ', PeopleFixtures::errors($refused)))->toContain(Words::get('vault_errors.already_acknowledged'));
    ($this->post)($second, "{$this->one}/phone")->assertNotFound();
    $seen = ($this->page)($second, 'console/critical-alerts/show', $this->one);
    // The id of a doctor goes out only with the take-over that names it.
    expect($seen['holder']['id'])->toBeNull();
    ($this->post)($this->doctor, "{$this->one}/outcome", ['outcome' => 'not_reached']);
    expect(($this->page)($second, 'console/critical-alerts/show', $this->one)['holder']['id'])->toBe(AlertFixtures::doctorId($this->doctor));
    expect([$seen['holder']['isYou'], $seen['numberUrl'], $seen['outcomeUrl'], $seen['taken']['by']])->toBe([false, null, null, 'Dr. Duty Doctor']);
});

it('is closed to a doctor off duty, to the patient and to the office; the list says why it is empty', function (): void {
    AlertFixtures::endShift($this->shift);
    $list = ($this->page)($this->doctor, 'console/critical-alerts/index', DAP_DESK);

    expect([$list['isOnDuty'], $list['alerts']])->toBe([false, []]);
    ($this->api)($this->doctor, 'GET')->assertNotFound();
    $supportLogin = FlowsFixtures::login(['OPS']);
    expect(ShareFixtures::console($this->user, DAP_DESK)->getStatusCode())->not->toBe(200)
        ->and(ShareFixtures::console($supportLogin, DAP_DESK)->getStatusCode())->not->toBe(200);
});

it('does the same in the doctor app', function (): void {
    $open = ($this->api)($this->doctor, 'GET', "/{$this->alert->id}")->assertOk();
    $taken = ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/acknowledge")->assertOk();
    $number = ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/phone")->assertOk();
    ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/outcome", ['outcome' => 'false_alarm'])->assertUnprocessable()->assertJsonPath('code', 'alert_note_required');
    $done = ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/outcome", ['outcome' => 'false_alarm', 'note' => 'Typed wrong'])->assertOk();

    expect([$open->json('data.may_acknowledge'), $open->json('data.may_see_number'), $open->json('data.person.name')])->toBe([true, false, 'Rahima Begum'])
        ->and([$taken->json('data.state'), $taken->json('data.holder.is_you')])->toBe(['taken', true])
        ->and($number->json('data'))->toHaveKeys(['number', 'whose', 'is_own'])
        ->and($done->json('data'))->toBe(['id' => $this->alert->id, 'state' => 'closed'])
        ->and(($this->api)($this->doctor, 'POST', "/{$this->alert->id}/acknowledge")->assertConflict()->json('code'))->toBe('already_acknowledged');
});

it('writes into both logs as whom each doctor acted: on duty, or as the supervisor of the shift, by both doors', function (): void {
    $leader = DutyFixtures::leader($this->shift);
    foreach ([$this->doctor, $leader] as $who) {
        ($this->page)($who, 'console/critical-alerts/show', $this->one);
        ($this->api)($who, 'GET', "/{$this->alert->id}")->assertOk();
    }
    ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/acknowledge")->assertOk();
    ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/phone")->assertOk();
    ($this->api)($this->doctor, 'POST', "/{$this->alert->id}/outcome", ['outcome' => 'not_reached'])->assertOk();
    ($this->api)($leader, 'POST', "/{$this->alert->id}/take-over", ['seen_doctor_id' => AlertFixtures::doctorId($this->doctor)])->assertOk();
    ($this->api)($leader, 'POST', "/{$this->alert->id}/outcome", ['outcome' => 'contacted_patient'])->assertOk();

    $looks = fn (User $who): array => DB::table('access_logs')->where('user_id', $who->id)->distinct()->pluck('role')->all();
    $acts = fn (User $who): array => DB::table('audit_logs')->where('actor_user_id', $who->id)->where('action', 'like', 'vault.alert.%')->orderBy('action')->pluck('actor_role', 'action')->all();
    expect([$looks($this->doctor), $looks($leader)])->toBe([['DUT'], ['SUP']])
        // "Not reached" escalates the alert in the same moment.
        ->and($acts($this->doctor))->toBe(['vault.alert.acknowledged' => 'DUT', 'vault.alert.escalated' => 'DUT', 'vault.alert.outcome' => 'DUT', 'vault.alert.phone_shown' => 'DUT'])
        ->and($acts($leader))->toBe(['vault.alert.outcome' => 'SUP', 'vault.alert.taken_over' => 'SUP']);
});

it('shows the latest value that joined the alert beside the first one, on the console and in the app', function (): void {
    expect(($this->page)($this->doctor, 'console/critical-alerts/show', $this->one)['latest'])->toBeNull();
    $this->clock->advance('3 minutes');
    AlertFixtures::danger($this->user, $this->person, '33');
    $this->clock->advance('3 minutes');
    AlertFixtures::danger($this->user, $this->person, '36.5');
    $props = ($this->page)($this->doctor, 'console/critical-alerts/show', $this->one);
    $app = ($this->api)($this->doctor, 'GET', "/{$this->alert->id}")->assertOk();

    expect(VaultPagesContract::mismatchesFor('console/critical-alerts/show', $props, ownSide: false))->toBe([])
        ->and([$props['value']['number'], $props['latest']['number']])->toBe(['31.25', '36.5'])
        ->and($props['latest']['observedAt'])->not->toBe($props['value']['observedAt'])
        ->and([$app->json('data.value.number'), $app->json('data.latest.number')])->toBe(['31.25', '36.5']);
});

it('gives the doctor app no way to the record: neither the value nor the report has an id there', function (): void {
    $fields = ['name_bn', 'name_en', 'number', 'unit', 'ref_low', 'ref_high', 'observed_at', 'source', 'is_report_withdrawn'];
    AlertFixtures::danger($this->user, $this->person, '36.5');
    $app = ($this->api)($this->doctor, 'GET', "/{$this->alert->id}")->assertOk();

    expect(array_keys($app->json('data.value')))->toBe($fields)->and(array_keys($app->json('data.latest')))->toBe($fields)
        ->and($app->getContent())->not->toContain($this->alert->observation_id, 'vault_item_id', $this->person->id);
});

it('puts the number of the open alerts beside the menu of a doctor on duty, and nothing beside that of others', function (): void {
    expect(($this->props)($this->doctor, DAP_DESK)['menuCounts']['critical-alerts'] ?? null)->toBe(1);
    AlertFixtures::endShift($this->shift);
    expect(($this->props)($this->doctor, DAP_DESK)['menuCounts']['critical-alerts'] ?? 0)->toBe(0);
});

it('asks again without keeping anybody signed in', function (): void {
    $session = FlowsFixtures::webSession($this->doctor, Surface::Console);
    $ask = function (array $headers) use ($session): int {
        app('auth')->forgetGuards();
        app()->forgetScopedInstances();
        $this->clock->advance('10 minutes');

        return $this->actingAs($this->doctor)->withSession($session)->get(DAP_DESK, $headers)->getStatusCode();
    };
    $statuses = array_map(fn (): int => $ask(['X-Dorodi-Poll' => '1']), range(1, 12));

    expect($statuses[0])->toBe(200)->and(end($statuses))->not->toBe(200);
});

it('keeps no word about a person in the addresses, in the audit log or in the notices of the doctors', function (): void {
    ($this->post)($this->doctor, "{$this->one}/acknowledge");
    ($this->post)($this->doctor, "{$this->one}/phone");
    ($this->post)($this->doctor, "{$this->one}/outcome", ['outcome' => 'other', 'note' => 'Secret words of the doctor']);
    $audit = DB::table('audit_logs')->whereIn('subject_id', [$this->alert->id, CriticalAlert::query()->sole()->observation_id])->get();

    expect($audit)->not->toBeEmpty()
        ->and((string) json_encode($audit))->not->toContain('Secret words', '31.25', 'Rahima', 'lucose');
});
