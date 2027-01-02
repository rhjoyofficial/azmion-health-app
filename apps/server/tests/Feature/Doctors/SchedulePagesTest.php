<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Http\Support\WeeklyPlanProps;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\CalendarChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\ScheduleFixtures;

/*
 * DC-17 and the writes of the schedule tab of AD-12 (plan-WP-11, the route table, decisions 32, 35, 39 and R9). Now is
 * Friday 15 January 2027, 12:00 in Dhaka; the doctor works on Sundays 09:00 to 11:00, and Sunday is the 17th.
 */

beforeEach(function (): void {
    $this->withoutVite(); // public/build is of the skeleton: the page is not in its manifest yet
    $this->clock = AccessFixtures::boot();
    $this->doctor = CalendarFixtures::doctor();
    $this->login = ScheduleFixtures::login($this->doctor);
    CalendarFixtures::block($this->doctor, 7, '09:00', '11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
    ScheduleFixtures::onConsole($this->login);
});

const WP11D_PAGE = '/console/schedule';

function wp11d_page(TestResponse $response): array
{
    return $response->assertOk()->viewData('page')['props'];
}

/** @param array<string, mixed> $body */
function wp11d_inertia(string $method, string $url, array $body = []): TestResponse
{
    return test()->from(WP11D_PAGE)->call($method, $url, $body, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_X_INERTIA_VERSION' => '']);
}

/** @return array<string, mixed> */
function wp11d_plan_body(array $blocks, int|string|null $version = 0, string $from = '2027-01-15'): array
{
    return ['effective_from' => $from, 'blocks' => $blocks, 'version' => $version];
}

it('shows the plan, the days off and the consults outside the hours, as the contract says, and is kept in no store', function (): void {
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00'));
    $leave = CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 10:00', '2027-01-17 11:00', ['created_by' => $this->login->id]);
    CalendarFixtures::exception($this->doctor, 'extra_hours', '2027-01-20 18:00', '2027-01-20 19:00');
    CalendarFixtures::exception($this->doctor, 'leave', '2027-01-10 09:00', '2027-01-15 12:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));

    $response = $this->get(WP11D_PAGE);
    $props = wp11d_page($response);
    $own = array_intersect_key($props, array_flip(['consentDueUrl', 'plan', 'actions']));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->viewData('page')['component'])->toBe('console/schedule/index')
        ->and(DoctorsPagesContract::mismatches('console/schedule/index', $own))->toBe([])
        ->and($props['plan']['blocks'])->toBe([[
            'weekday' => 7, 'start' => '09:00', 'end' => '11:00', 'slotMinutes' => 30, 'modes' => ['video', 'audio'], 'specialityId' => null,
            'validFrom' => '2009-01-01', 'validTo' => null,
        ]])
        ->and(array_column($props['plan']['exceptions'], 'kind'))->toBe(['leave', 'extra_hours'])
        ->and($props['plan']['exceptions'][0])->toMatchArray([
            'id' => $leave, 'startsAt' => '2027-01-17T04:00:00Z', 'endsAt' => '2027-01-17T05:00:00Z', 'removeUrl' => url(WP11D_PAGE."/exceptions/{$leave}"),
        ])
        ->and($props['plan']['keptConsults'])->toBe([['startsAt' => '2027-01-17T04:00:00Z', 'endsAt' => '2027-01-17T04:30:00Z', 'status' => 'booked', 'cannotCome' => true]])
        ->and($props['plan']['effectiveFrom'])->toBe(['first' => '2027-01-15', 'last' => '2027-02-15'])
        ->and([$props['plan']['version'], $props['plan']['defaultSlotMinutes'], $props['plan']['maxBlocks']])->toBe([0, 15, 28])
        ->and(array_column($props['plan']['specialities'], 'id'))->toBe([CalendarFixtures::primary($this->doctor)]);
});

it('says which speciality of the doctor is switched off: a block in it gives no times', function (): void {
    DB::table('doctor_specialities')->insert(['doctor_id' => $this->doctor, 'speciality_id' => $off = CalendarFixtures::speciality(), 'is_primary' => false]);
    DB::table('specialities')->where('id', $off)->update(['is_active' => false]);

    $plan = wp11d_page($this->get(WP11D_PAGE))['plan'];
    expect(array_column($plan['specialities'], 'isActive', 'id'))->toBe([CalendarFixtures::primary($this->doctor) => true, $off => false]);
});

it('shows a note only to the side that wrote it, on the console and on the tab', function (): void {
    $staff = AccessFixtures::staff(['OPS']);
    foreach (['leave' => '17', 'blocked' => '18'] as $kind => $day) {
        foreach ([[$this->login, 'DOCTOR', '09:00'], [$staff, 'STAFF', '10:00']] as [$writer, $side, $at]) {
            CalendarFixtures::exception($this->doctor, $kind, "2027-01-{$day} {$at}", "2027-01-{$day} 10:30", ['created_by' => $writer->id, 'note' => "{$side}-{$kind}"]);
        }
    }

    $own = $this->get(WP11D_PAGE);
    $rows = array_column(wp11d_page($own)['plan']['exceptions'], 'note', 'startsAt');
    expect(array_values($rows))->toBe(['DOCTOR-leave', null, 'DOCTOR-blocked', null])
        ->and($own->getContent())->not->toContain('STAFF-');

    $tab = app(WeeklyPlanProps::class)->staffTab(Doctor::query()->findOrFail($this->doctor), $staff);
    expect(array_column($tab['plan']['exceptions'], 'note'))->toBe([null, 'STAFF-leave', null, 'STAFF-blocked'])
        ->and(json_encode($tab))->not->toContain('DOCTOR-')
        ->and(DoctorsPagesContract::typeMismatches('DoctorScheduleTab', $tab))->toBe([])
        ->and($tab['actions'])->toBe(['save' => url("/admin/doctors/{$this->doctor}/schedule"), 'addException' => url("/admin/doctors/{$this->doctor}/schedule/exceptions")]);

    // The buttons: staff lift everything, the doctor everything but a block of staff.
    expect(array_map(fn (array $row): bool => $row['removeUrl'] !== null, wp11d_page($this->get(WP11D_PAGE))['plan']['exceptions']))->toBe([true, true, false, false])
        ->and(array_filter(array_column($tab['plan']['exceptions'], 'removeUrl')))->toHaveCount(4);
});

it('says by the cause whether the doctor comes to a consult outside the hours: yes after a changed plan, no in days off or while suspended', function (): void {
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:30'));
    $seen = fn (): array => array_column(wp11d_page($this->get(WP11D_PAGE))['plan']['keptConsults'], 'cannotCome', 'startsAt');
    [$early, $late] = ['2027-01-17T03:00:00Z', '2027-01-17T04:30:00Z'];

    wp11d_inertia('PUT', WP11D_PAGE, wp11d_plan_body([ScheduleFixtures::block(7, '10:00', '11:00')]))->assertStatus(303);
    expect($seen())->toBe([$early => false]);

    CalendarFixtures::exception($this->doctor, 'blocked', '2027-01-17 10:30', '2027-01-17 11:00');
    DB::transaction(fn (): array => app(ReconcileSlots::class)->handle($this->doctor));
    expect($seen())->toBe([$early => false, $late => true]);

    DB::table('doctors')->where('id', $this->doctor)->update(['status' => 'suspended', 'is_bookable' => false]);
    $tab = app(WeeklyPlanProps::class)->staffTab(Doctor::query()->findOrFail($this->doctor), AccessFixtures::staff(['OPS']));
    expect(array_column($tab['plan']['keptConsults'], 'cannotCome', 'startsAt'))->toBe([$early => true, $late => true]);
});

it('previews without a store and without a change, and saves with the number the page got', function (): void {
    CalendarFixtures::hold(CalendarFixtures::slotAt($this->doctor, '2027-01-17 09:00'));
    $body = wp11d_plan_body([ScheduleFixtures::block(7, '10:00', '11:00')]);
    $before = ScheduleFixtures::rows($this->doctor);

    $preview = $this->postJson(WP11D_PAGE.'/preview', $body)->assertOk();
    expect($preview->headers->get('Cache-Control'))->toContain('no-store')
        ->and($preview->json())->toBe(['timesRemoved' => 9, 'timesAdded' => 0, 'keptConsults' => [['startsAt' => '2027-01-17T03:00:00Z', 'endsAt' => '2027-01-17T03:30:00Z', 'status' => 'held', 'cannotCome' => false]]])
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);

    wp11d_inertia('PUT', WP11D_PAGE, $body)->assertStatus(303)->assertRedirect(WP11D_PAGE);
    expect(ScheduleFixtures::version($this->doctor))->toBe(1)
        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['10:00', '10:30']);

    // The same page once more: somebody has saved in between.
    $before = ScheduleFixtures::rows($this->doctor);
    wp11d_inertia('PUT', WP11D_PAGE, $body)->assertStatus(409);
    $this->putJson(WP11D_PAGE, $body)->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
});

it('refuses a plan that cannot be, and names the field', function (array $change, string $field): void {
    $before = ScheduleFixtures::rows($this->doctor);
    $body = array_replace_recursive(wp11d_plan_body([ScheduleFixtures::block(1, '09:00', '10:00')]), $change);
    foreach (['preview' => $this->postJson(WP11D_PAGE.'/preview', $body), 'save' => $this->putJson(WP11D_PAGE, $body)] as $way => $answer) {
        $answer->assertStatus(422);
        expect([$way, in_array($field, array_keys($answer->json('errors')), true)])->toBe([$way, true]);
    }
    expect(ScheduleFixtures::rows($this->doctor))->toEqual($before);
})->with([
    'no such day' => [['effective_from' => '2027-02-30'], 'effective_from'],
    'yesterday' => [['effective_from' => '2027-01-14'], 'effective_from'],
    'weekday 0' => [['blocks' => [['weekday' => 0]]], 'blocks.0.weekday'],
    'weekday 8' => [['blocks' => [['weekday' => 8]]], 'blocks.0.weekday'],
    'start off the mark' => [['blocks' => [['start' => '09:02']]], 'blocks.0.start'],
    'start at 24:00' => [['blocks' => [['start' => '24:00']]], 'blocks.0.start'],
    'end at 24:05' => [['blocks' => [['end' => '24:05']]], 'blocks.0.end'],
    'a time with seconds' => [['blocks' => [['end' => '10:00:00']]], 'blocks.0.end'],
    'end before start' => [['blocks' => [['end' => '08:00']]], 'blocks.0.end'],
    'no length' => [['blocks' => [['end' => '09:00']]], 'blocks.0.end'],
    'not whole consults' => [['blocks' => [['end' => '10:15']]], 'blocks.0.end'],
    'no minutes' => [['blocks' => [['slot_minutes' => 0]]], 'blocks.0.slot_minutes'],
    'minutes over the range' => [['blocks' => [['slot_minutes' => 65, 'end' => '10:05']]], 'blocks.0.slot_minutes'],
    'minutes off the step' => [['blocks' => [['slot_minutes' => 12]]], 'blocks.0.slot_minutes'],
    'a kind we do not have' => [['blocks' => [['modes' => ['chat', 'audio']]]], 'blocks.0.modes.0'],
    'one kind twice' => [['blocks' => [['modes' => ['audio', 'audio']]]], 'blocks.0.modes'],
    'a speciality that is no id' => [['blocks' => [['speciality_id' => 'x']]], 'blocks.0.speciality_id'],
    'a foreign speciality' => [['blocks' => [['speciality_id' => '00000000-0000-7000-8000-000000000001']]], 'blocks'],
    'two blocks over each other' => [['blocks' => [1 => ScheduleFixtures::block(1, '09:30', '10:30')]], 'blocks.1.start'],
    'a word too many' => [['blocks' => [['valid_from' => '2020-01-01']]], 'blocks.0'],
]);

it('takes no more than 28 blocks, and two blocks that only touch', function (): void {
    $blocks = [];
    foreach (range(1, 7) as $weekday) {
        foreach (['08', '09', '10', '11'] as $hour) {
            $blocks[] = ScheduleFixtures::block($weekday, "{$hour}:00", sprintf('%02d:00', (int) $hour + 1));
        }
    }
    $this->putJson(WP11D_PAGE, wp11d_plan_body([...$blocks, ScheduleFixtures::block(1, '20:00', '21:00')]))->assertStatus(422)->assertJsonValidationErrors(['blocks'], 'errors');
    wp11d_inertia('PUT', WP11D_PAGE, wp11d_plan_body($blocks))->assertStatus(303)->assertSessionHasNoErrors();
    expect(ScheduleFixtures::plan($this->doctor))->toHaveCount(29);
});

it('adds and removes a day off, and says how many consults stand in it', function (): void {
    CalendarFixtures::book(CalendarFixtures::slotAt($this->doctor, '2027-01-17 10:00'));
    wp11d_inertia('POST', WP11D_PAGE.'/exceptions', ['kind' => 'leave', 'starts_at' => '2027-01-17 00:00', 'ends_at' => '2027-01-18 00:00', 'note' => '  Family  '])->assertStatus(303)
        ->assertSessionHas('inertia.flash_data.toast', fn (array $toast): bool => $toast['type'] === 'warning' && str_contains($toast['message'], '1'));

    $row = DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->first();
    expect([$row->kind, $row->note, $row->created_by, $row->slot_minutes])->toBe(['leave', 'Family', $this->login->id, null])

        ->and(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe([]);

    wp11d_inertia('DELETE', WP11D_PAGE."/exceptions/{$row->id}")->assertStatus(303)->assertSessionHas('inertia.flash_data.toast.type', 'success');
    expect(CalendarFixtures::starts($this->doctor, '2027-01-17'))->toBe(['09:00', '09:30', '10:30']);
});

it('refuses a day off that cannot be, and names the field', function (array $change, string $field, int $status): void {
    $before = ScheduleFixtures::rows($this->doctor);
    $answer = $this->postJson(WP11D_PAGE.'/exceptions', [...['kind' => 'leave', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00'], ...$change]);
    $answer->assertStatus($status);
    expect(array_keys($answer->json('errors') ?? []))->toContain($field)
        ->and(ScheduleFixtures::rows($this->doctor))->toEqual($before);
})->with([
    'blocked is for staff' => [['kind' => 'blocked'], 'kind', 422],
    'no such kind' => [['kind' => 'holiday'], 'kind', 422],
    'end before start' => [['ends_at' => '2027-01-20 08:00'], 'ends_at', 422],
    '367 days' => [['ends_at' => '2028-01-22 09:00'], 'ends_at', 422],
    'in the past' => [['starts_at' => '2027-01-15 11:00'], 'starts_at', 422],
    'minutes on a leave' => [['slot_minutes' => 30], 'slot_minutes', 422],
    'extra hours without minutes' => [['kind' => 'extra_hours', 'modes' => ['audio']], 'slot_minutes', 422],
    'extra hours without a kind' => [['kind' => 'extra_hours', 'slot_minutes' => 30], 'modes', 422],
    'extra hours off the mark' => [['kind' => 'extra_hours', 'slot_minutes' => 5, 'modes' => ['audio'], 'ends_at' => '2027-01-20 10:03'], 'ends_at', 422],
    'extra hours, no whole consults' => [['kind' => 'extra_hours', 'slot_minutes' => 25, 'modes' => ['audio']], 'ends_at', 422],
    'extra hours of 25 hours' => [['kind' => 'extra_hours', 'slot_minutes' => 30, 'modes' => ['audio'], 'ends_at' => '2027-01-21 10:00'], 'ends_at', 422],
    'extra hours over the working hours' => [['kind' => 'extra_hours', 'slot_minutes' => 30, 'modes' => ['audio'], 'starts_at' => '2027-01-17 10:30', 'ends_at' => '2027-01-17 12:00'], 'starts_at', 422],
    'a note that is a book' => [['note' => str_repeat('a', 301)], 'note', 422],
]);

it('lets staff with the key change a calendar, with a reason, and tells the doctor', function (): void {
    ScheduleFixtures::notice(CalendarChange::NOTICE);
    $base = "/admin/doctors/{$this->doctor}/schedule";
    AccessFixtures::actor(['OPS']);

    $this->putJson($base, wp11d_plan_body([ScheduleFixtures::block(1, '09:00', '10:00')]))->assertStatus(422)->assertJsonValidationErrors(['reason'], 'errors');
    wp11d_inertia('PUT', $base, [...wp11d_plan_body([ScheduleFixtures::block(1, '09:00', '10:00')]), 'reason' => 'Asked by phone'])->assertStatus(303);
    $this->postJson("{$base}/exceptions", ['kind' => 'blocked', 'starts_at' => '2027-01-18 09:00', 'ends_at' => '2027-01-18 09:30'])->assertStatus(422);
    wp11d_inertia('POST', "{$base}/exceptions", ['kind' => 'blocked', 'starts_at' => '2027-01-18 09:00', 'ends_at' => '2027-01-18 09:30', 'reason' => 'Complaint'])->assertStatus(303);
    $id = DB::table('schedule_exceptions')->where('doctor_id', $this->doctor)->value('id');
    expect(CalendarFixtures::starts($this->doctor, '2027-01-18'))->toBe(['09:30']);

    $this->deleteJson("{$base}/exceptions/{$id}")->assertStatus(422);
    $other = CalendarFixtures::doctor();
    $this->deleteJson("/admin/doctors/{$other}/schedule/exceptions/{$id}", ['reason' => 'x'])->assertNotFound();
    wp11d_inertia('DELETE', "{$base}/exceptions/{$id}", ['reason' => 'Closed'])->assertStatus(303);
    expect(CalendarFixtures::starts($this->doctor, '2027-01-18'))->toBe(['09:00', '09:30'])
        ->and(ScheduleFixtures::noticeCount($this->doctor, CalendarChange::NOTICE))->toBe(3);
});

it('opens to nobody else: every route, every wrong reader', function (): void {
    $id = CalendarFixtures::exception($this->doctor, 'leave', '2027-01-17 09:00', '2027-01-17 10:00');
    $blocked = CalendarFixtures::exception($this->doctor, 'blocked', '2027-01-18 09:00', '2027-01-18 10:00');
    $before = ScheduleFixtures::rows($this->doctor);
    $plan = [...wp11d_plan_body([]), 'reason' => 'x'];
    $leave = ['kind' => 'leave', 'starts_at' => '2027-01-20 09:00', 'ends_at' => '2027-01-20 10:00', 'reason' => 'x'];
    $console = [['GET', WP11D_PAGE, []], ['POST', WP11D_PAGE.'/preview', $plan], ['PUT', WP11D_PAGE, $plan], ['POST', WP11D_PAGE.'/exceptions', $leave], ['DELETE', WP11D_PAGE."/exceptions/{$id}", []]];
    $base = "/admin/doctors/{$this->doctor}/schedule";
    $admin = [['PUT', $base, $plan], ['POST', "{$base}/exceptions", $leave], ['DELETE', "{$base}/exceptions/{$id}", ['reason' => 'x']]];
    $answers = fn (array $routes): array => array_values(array_unique(array_map(fn (array $route): int => $this->json(...$route)->getStatusCode(), $routes)));

    // Another doctor: the own calendar, never this one.
    $other = ScheduleFixtures::login(CalendarFixtures::doctor());
    ScheduleFixtures::onConsole($other);
    $this->deleteJson(WP11D_PAGE."/exceptions/{$id}")->assertNotFound();
    // The doctor on a block of staff.
    ScheduleFixtures::onConsole($this->login);
    $this->deleteJson(WP11D_PAGE."/exceptions/{$blocked}")->assertForbidden();

    // An applicant: a doctor login with no role yet.
    $applicant = User::query()->findOrFail(DB::table('doctors')->where('id', CalendarFixtures::doctor())->value('user_id'));
    ScheduleFixtures::onConsole($applicant);
    expect($answers($console))->toBe([403, 404]); // 404: the row of another doctor is not found, whoever asks

    // Staff without the key do not learn that the doctor is there; with it, a doctor who was never approved is not found.
    foreach (['FIN', 'ML', 'CE'] as $role) {
        AccessFixtures::actor([$role]);
        expect([$role, $answers($admin)])->toBe([$role, [404]]);
    }
    DB::table('doctors')->where('id', $applicant = (string) Doctor::factory()->create()->id)->update(['status' => 'draft', 'is_bookable' => false]);
    AccessFixtures::actor(['OPS']);
    $this->putJson("/admin/doctors/{$applicant}/schedule", $plan)->assertNotFound();
    expect(array_unique(array_map(fn (array $route): int => $this->json(...$route)->getStatusCode(), $console)))->not->toContain(200)
        ->and(ScheduleFixtures::rows($this->doctor)['slots'])->toEqual($before['slots'])
        ->and(ScheduleFixtures::rows($this->doctor)['exceptions'])->toEqual($before['exceptions']);

    auth()->logout();
    $this->flushSession();
    expect($answers([...$console, ...$admin]))->toBe([401]);
});

it('names every route with its surface and its limiter', function (): void {
    $names = ['console.schedule', 'console.schedule.preview', 'console.schedule.save', 'console.schedule.exceptions.add', 'console.schedule.exceptions.remove',
        'admin.doctors.schedule.save', 'admin.doctors.schedule.exceptions.add', 'admin.doctors.schedule.exceptions.remove'];
    foreach ($names as $name) {
        $route = Route::getRoutes()->getByName($name);
        $surface = str_starts_with($name, 'console') ? 'console' : 'admin';
        expect($route)->not->toBeNull($name)
            ->and($route->defaults['surface'] ?? null)->toBe($surface, $name)
            ->and($route->gatherMiddleware())->toContain('auth', 'device-session', "surface:{$surface}", 'idle', 'throttle:api');
    }
});
