<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Http\Support\DoctorDutyTab;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;

/*
 * AD-14 and the duty tab of AD-12 through their addresses (plan-WP-11 routes, group E1). What the Actions refuse is in
 * RosterTest; here: who gets in, what the page is sent, and that no name and no time ever stands in an address.
 */

beforeEach(function (): void {
    $this->withoutVite();
    RosterFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->ops = AccessFixtures::actor(['OPS']);
});

/** @return array<string, mixed> */
function wp11e1_roster(string $query = '?week=2027-01-11'): array
{
    $response = test()->withHeaders(SettingsFixtures::inertia())->get('/admin/roster'.$query)->assertOk();
    test()->flushHeaders();
    // The page's own props: what every page is sent (HandleInertiaRequests) is not in its type.
    expect($response->json('component'))->toBe('admin/roster/index')
        ->and(DoctorsPagesContract::mismatches('admin/roster/index', $own = array_diff_key($response->json('props'), array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson']))))->toBe([]);

    return $own;
}

/** @return array<string, mixed> */
function wp11e1_times(string $from = '2027-01-17 20:00', string $to = '2027-01-18 08:00'): array
{
    return ['kind' => 'instant_gp', 'starts_at' => $from, 'ends_at' => $to, 'reason' => 'New week'];
}

it('is for staff who plan, and for nobody else', function (array $roles, int $status): void {
    AccessFixtures::signIn(AccessFixtures::staff($roles));

    $this->get('/admin/roster')->assertStatus($status);
    $this->post('/admin/roster/shifts', wp11e1_times())->assertStatus($status === 200 ? 303 : $status);
})->with([
    'operations' => [['OPS'], 200], 'medical lead' => [['ML'], 200], 'admin' => [['ADM'], 200],
    'finance' => [['FIN'], 403],
]);

it('does not let a supervisor in, who holds the same key', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    AccessFixtures::signIn(RosterFixtures::login($this->boss));

    $answer = $this->getJson('/admin/roster');
    expect($answer->status())->toBeIn([302, 303, 403, 404]);
    $cancel = $this->postJson("/admin/roster/shifts/{$shift->id}/cancel", ['reason' => 'x', 'version' => RosterFixtures::version($shift)]);
    expect($cancel->status())->toBeGreaterThanOrEqual(400)
        ->and($shift->refresh()->status)->toBe('planned');
});

it('shows the week with drafts, seats, versions and what may be done', function (): void {
    $draft = RosterFixtures::draft($this->boss, [$this->duty]);
    $live = RosterFixtures::live($this->boss, [$this->duty], '2027-01-16 20:00', '2027-01-17 02:00');
    RosterFixtures::draft(null, [], '2027-01-18 08:00', '2027-01-18 12:00');

    $page = wp11e1_roster();
    $rows = array_column($page['shifts'], null, 'version');
    expect($page['week']['monday'])->toBe('2027-01-11')
        ->and($page['week']['nextUrl'])->toContain('week=2027-01-18')
        ->and(array_column(array_column($page['shifts'], 'shift'), 'id'))->toBe([$live->id, $draft->id])
        ->and($page['maxHours'])->toBeInt()
        ->and($page['leftOut'])->toBeNull()
        ->and($page['swapRequests'])->toBe([]);

    $row = $rows[RosterFixtures::version($draft)];
    expect($row['isPublished'])->toBeFalse()
        ->and($row['seats'][0])->toMatchArray(['doctorName' => 'Dr. Boss', 'role' => 'supervisor'])
        ->and($row['actions']['publish'])->not->toBeNull()
        ->and($row['actions']['cancel'])->toBeNull();
    $row = $rows[RosterFixtures::version($live)];
    expect($row['actions']['remove'])->toBeNull()
        ->and($row['actions']['cancel'])->not->toBeNull()
        // A live shift keeps a supervisor: the seat is replaced and has no way off.
        ->and($row['seats'][0]['removeUrl'])->toBeNull()
        ->and($row['seats'][1]['removeUrl'])->not->toBeNull();
});

it('shows a shift over Sunday midnight in both weeks', function (): void {
    $shift = RosterFixtures::draft($this->boss, [$this->duty], '2027-01-17 20:00', '2027-01-18 08:00');

    foreach (['?week=2027-01-11', '?week=2027-01-18', '?week=2027-01-20'] as $query) {
        expect(wp11e1_roster($query)['shifts'][0]['shift']['id'])->toBe($shift->id);
    }
    expect(wp11e1_roster('?week=2027-01-25')['shifts'])->toBe([])
        ->and(wp11e1_roster('?week=nonsense')['week']['monday'])->toBe('2027-01-11')
        ->and(wp11e1_roster('?week[]=2027-01-25')['week']['monday'])->toBe('2027-01-11');
});

it('offers only doctors who may work, with the roles they hold', function (): void {
    RosterFixtures::doctor([], 'Without a role');
    RosterFixtures::doctor(['DUT'], 'Ended', '2027-01-14');
    $away = RosterFixtures::doctor(['DUT'], 'Suspended');
    DB::table('doctors')->where('id', $away->id)->update(['status' => 'suspended', 'is_bookable' => false]);
    $both = RosterFixtures::doctor(['DUT', 'SUP'], 'Alia');

    $choices = wp11e1_roster()['seatChoices'];
    expect(array_column($choices, 'name'))->toBe(['Dr. Alia', 'Dr. Boss', 'Dr. Duty'])
        ->and($choices[0]['doctorId'])->toBe($both->id)
        ->and($choices[0]['roles'])->toEqualCanonicalizing(['duty_doctor', 'supervisor']);
});

it('plans, fills, publishes and cancels a shift through the page', function (): void {
    $this->from('/admin/roster?week=2027-01-11')->post('/admin/roster/shifts', wp11e1_times())->assertStatus(303)->assertRedirect('/admin/roster?week=2027-01-11');
    $shift = DutyShift::query()->sole();
    $path = "/admin/roster/shifts/{$shift->id}";
    expect($shift->starts_at->toIso8601String())->toBe('2027-01-17T14:00:00+00:00');

    $this->patch($path, [...wp11e1_times('2027-01-17 21:00'), 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    foreach ([[$this->boss, 'supervisor'], [$this->duty, 'duty_doctor']] as [$doctor, $role]) {
        $this->post("{$path}/members", ['doctor_id' => $doctor->id, 'role' => $role, 'reason' => 'Fits', 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    }
    $this->post("{$path}/publish", ['confirm' => false, 'reason' => 'Ready', 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    expect($shift->refresh()->published_at)->not->toBeNull()
        ->and($shift->starts_at->toIso8601String())->toBe('2027-01-17T15:00:00+00:00')
        ->and(RosterFixtures::notices($this->duty, 'doctor.shift_published'))->toBe(1);

    $extra = RosterFixtures::doctor(['DUT'], 'Extra');
    $this->post("{$path}/members", ['doctor_id' => $extra->id, 'role' => 'duty_doctor', 'reason' => 'Busy night', 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    $seat = RosterFixtures::seat($shift, $extra);
    $this->delete("{$path}/members/{$seat->id}", ['reason' => 'Not needed', 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    expect(RosterFixtures::seat($shift, $extra))->toBeNull();

    $this->post("{$path}/cancel", ['reason' => 'Closed that night', 'version' => RosterFixtures::version($shift)])->assertSessionHasNoErrors();
    expect($shift->refresh()->status)->toBe('cancelled');
});

it('deletes a draft and answers 404 for a shift that is not there', function (): void {
    $draft = RosterFixtures::draft($this->boss, []);
    $this->delete("/admin/roster/shifts/{$draft->id}", ['reason' => 'Twice', 'version' => RosterFixtures::version($draft)])->assertSessionHasNoErrors();
    expect(DutyShift::query()->count())->toBe(0);

    $gone = "/admin/roster/shifts/{$draft->id}";
    $this->postJson("{$gone}/publish", ['confirm' => true, 'reason' => 'x'])->assertNotFound();
    $this->deleteJson($gone, ['reason' => 'x'])->assertNotFound();
    $this->postJson('/admin/roster/shifts/abc/cancel', ['reason' => 'x'])->assertNotFound();
});

it('does not take a member of another shift off', function (): void {
    $one = RosterFixtures::live($this->boss, [$this->duty]);
    $two = RosterFixtures::live($this->boss, [], '2027-01-19 08:00', '2027-01-19 12:00');
    $seat = RosterFixtures::seat($one, $this->duty);

    $this->deleteJson("/admin/roster/shifts/{$two->id}/members/{$seat->id}", ['reason' => 'x', 'version' => RosterFixtures::version($two)])->assertNotFound();
    expect(RosterFixtures::seat($one, $this->duty))->not->toBeNull();
});

it('asks for the version and a reason on every write of a shift', function (): void {
    $shift = RosterFixtures::live($this->boss, [$this->duty]);
    $path = "/admin/roster/shifts/{$shift->id}";
    $old = RosterFixtures::version($shift);
    DB::table('duty_shifts')->where('id', $shift->id)->update(['updated_at' => now()->addMinute()]);

    $this->postJson("{$path}/cancel", ['reason' => 'x', 'version' => $old])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    $this->postJson("{$path}/cancel", ['reason' => 'x'])->assertStatus(409);
    $this->postJson("{$path}/cancel", ['version' => RosterFixtures::version($shift)])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    expect($shift->refresh()->status)->toBe('planned');
});

it('tells the planner once which times stand in the way', function (): void {
    CalendarFixtures::everyDay($this->duty->id, '09:00', '11:00');
    DB::transaction(fn () => app(ReconcileSlots::class)->handle($this->duty->id));
    CalendarFixtures::book(CalendarFixtures::slotAt($this->duty->id, '2027-01-17 09:30'));
    $shift = RosterFixtures::draft($this->boss, []);

    $page = $this->withHeaders(SettingsFixtures::inertia('http://localhost/admin/roster?week=2027-01-11'))->followingRedirects()
        ->post("/admin/roster/shifts/{$shift->id}/members", ['doctor_id' => $this->duty->id, 'role' => 'duty_doctor', 'reason' => 'x', 'version' => RosterFixtures::version($shift)]);

    expect($page->json('props.errors.doctor_id'))->not->toBeNull()
        ->and($page->json('flash.rosterRefused.problem'))->toBe('slot_clash')
        ->and($page->json('flash.rosterRefused.doctorName'))->toBe('Dr. Duty')
        ->and($page->json('flash.rosterRefused.times.0.startsAt'))->toStartWith('2027-01-17T09:30')
        ->and($page->json('url'))->toBe('/admin/roster?week=2027-01-11');
    $again = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/roster?week=2027-01-11');
    expect($again->json('flash.rosterRefused'))->toBeNull();
});

it('copies a week and says once who was left out, never in the address', function (): void {
    RosterFixtures::live($this->boss, [$this->duty], '2027-01-16 08:00', '2027-01-16 12:00');
    DB::table('user_roles')->where('user_id', $this->duty->user_id)->whereIn('role_id', DB::table('roles')->where('code', 'DUT')->select('id'))->update(['revoked_at' => now()]);

    $answer = $this->post('/admin/roster/copy-week', ['from' => '2027-01-11', 'to' => '2027-01-18', 'reason' => 'Same again'])->assertStatus(303);
    expect((string) $answer->headers->get('Location'))->toEndWith('/admin/roster?week=2027-01-18');

    $page = wp11e1_roster('?week=2027-01-18');
    expect($page['leftOut'])->toHaveCount(1)
        ->and($page['leftOut'][0])->toMatchArray(['doctorName' => 'Dr. Duty', 'reason' => 'role_missing'])
        ->and($page['shifts'])->toHaveCount(1)
        ->and(wp11e1_roster('?week=2027-01-18')['leftOut'])->toBeNull();
});

it('refuses times that are not times', function (array $fields): void {
    $this->postJson('/admin/roster/shifts', [...wp11e1_times(), ...$fields])->assertUnprocessable()->assertJsonPath('code', 'validation_failed');
    expect(DutyShift::query()->count())->toBe(0);
})->with([
    'no kind' => [['kind' => 'night']], 'a word' => [['starts_at' => 'tomorrow']], 'with a zone' => [['ends_at' => '2027-01-18T08:00:00Z']],
    'a list' => [['speciality_id' => ['x']]], 'a long reason' => [['reason' => str_repeat('a', 501)]],
]);

it('keeps the pages fast: one shift more is one read of its version more, and nothing else', function (): void {
    $count = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        wp11e1_roster('?week=2027-01-18');

        return count(DB::getQueryLog());
    };
    RosterFixtures::draft($this->boss, [$this->duty], '2027-01-18 08:00', '2027-01-18 09:00');
    $count();
    $one = $count();
    foreach (range(10, 16) as $hour) {
        RosterFixtures::draft($this->boss, [$this->duty], "2027-01-18 {$hour}:00", "2027-01-18 {$hour}:30");
    }

    // The version of a shift is read by its key, one small read each (ETag::of has no form for many rows). Nothing else grows.
    expect($count())->toBe($one + 7);
});

describe('the duty roles of one doctor', function (): void {
    beforeEach(function (): void {
        $this->admin = AccessFixtures::actor(['ADM']);
    });

    /** @return array<string, mixed> */
    function wp11e1_tab(User $viewer, Doctor $doctor): array
    {
        $tab = app(DoctorDutyTab::class)->props($viewer, $doctor);
        expect(DoctorsPagesContract::typeMismatches('DoctorDutyTab', $tab))->toBe([]);

        return $tab;
    }

    it('shows roles, coming shifts and the way to save', function (): void {
        $live = RosterFixtures::live($this->boss, [$this->duty]);
        RosterFixtures::draft($this->boss, [$this->duty], '2027-01-19 08:00', '2027-01-19 12:00');
        $tab = wp11e1_tab($this->admin, $this->duty);

        expect($tab['roles'])->toBe(['DUT'])
            ->and($tab['shifts'])->toHaveCount(1)
            ->and($tab['shifts'][0]['shift']['id'])->toBe($live->id)
            ->and($tab['shifts'][0]['role'])->toBe('duty_doctor')
            ->and($tab['saveRoles']['stepUp'])->toBeTrue()
            ->and(wp11e1_tab($this->ops, $this->duty)['saveRoles'])->toBeNull();

        DB::table('doctors')->where('id', $this->duty->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        expect(wp11e1_tab($this->admin, $this->duty->refresh())['saveRoles'])->toBeNull();
    });

    it('saves them behind the second step and the key of roles', function (): void {
        $url = "/admin/doctors/{$this->duty->id}/duty-roles";
        $body = ['roles' => ['DUT', 'SUP'], 'expected' => wp11e1_tab($this->admin, $this->duty)['rolesVersion'], 'reason' => 'Now also looks after a shift'];

        AccessFixtures::signIn($this->ops);
        $this->putJson($url, $body)->assertForbidden();
        AccessFixtures::signIn($this->admin, stepUp: false);
        $this->putJson($url, $body)->assertForbidden()->assertJsonPath('code', 'step_up_required');
        AccessFixtures::signIn($this->admin);
        $this->putJson($url, [...$body, 'roles' => ['ADM']])->assertUnprocessable();
        expect(wp11e1_tab($this->admin, $this->duty)['roles'])->toBe(['DUT']);

        $this->put($url, $body)->assertStatus(303)->assertSessionHasNoErrors();
        expect(wp11e1_tab($this->admin, $this->duty)['roles'])->toEqualCanonicalizing(['DUT', 'SUP']);
        $this->putJson($url, $body)->assertStatus(409);
    });
});
