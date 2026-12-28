<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Roster\SaveShift;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShiftSwapRequest;
use App\Modules\Foundation\SignIn\Surface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\AccessFixtures;
use Tests\Support\CalendarFixtures;
use Tests\Support\DoctorsPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SwapFixtures;

/*
 * Swap requests through their addresses, and what DC-18 and AD-14 are sent about them (plan-WP-11 decision 45 and its
 * routes; privacy review M4, M5, L7). The rules themselves are in ShiftSwapTest.
 */

beforeEach(function (): void {
    $this->withoutVite();
    $this->clock = SwapFixtures::boot();
    $this->boss = RosterFixtures::doctor(['SUP'], 'Boss');
    $this->duty = RosterFixtures::doctor(['DUT'], 'Duty');
    $this->other = RosterFixtures::doctor(['DUT'], 'Other');
    $this->shift = RosterFixtures::live($this->boss, [$this->duty]);
    $this->url = "/console/shifts/{$this->shift->id}/swap-requests";
});

function wp11e2_as(Doctor $doctor): void
{
    $user = RosterFixtures::login($doctor);
    test()->flushHeaders();
    test()->actingAs($user)->withSession(FlowsFixtures::webSession($user, Surface::Console));
}

/** @return array<string, mixed> the page's own props, checked against its type */
function wp11e2_page(string $component, string $address): array
{
    $response = test()->withHeaders(SettingsFixtures::inertia())->get($address)->assertOk();
    test()->flushHeaders();
    expect($response->json('component'))->toBe($component)
        ->and(DoctorsPagesContract::mismatches($component, $own = array_diff_key($response->json('props'), array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode', 'sidebar', 'sessionTimeout', 'notices', 'stepUp', 'problem', 'pickedPerson', 'unreadNotices']))))->toBe([]);

    return $own;
}

/** @return array<string, mixed> */
function wp11e2_mine(Doctor $doctor, string $week = '2027-01-11'): array
{
    wp11e2_as($doctor);

    return wp11e2_page('console/shifts/index', "/console/shifts?week={$week}");
}

/** @return array<string, mixed> */
function wp11e2_plan(string $query = '&tab=swap_requests'): array
{
    return wp11e2_page('admin/roster/index', "/admin/roster?week=2027-01-11{$query}");
}

it('goes from the question to the new roster through the pages', function (): void {
    wp11e2_as($this->duty);
    $this->from('/console/shifts?week=2027-01-11')->post($this->url, ['kind' => 'swap', 'to_doctor_id' => $this->other->id, 'note' => 'My exam'])
        ->assertStatus(303)->assertRedirect('/console/shifts?week=2027-01-11')->assertSessionHasNoErrors();
    $request = DutyShiftSwapRequest::query()->sole();

    // The colleague has no seat on this shift and still gets to the question.
    $ask = wp11e2_mine($this->other)['swapAsks'][0];
    expect($ask)->toMatchArray(['requesterName' => 'Dr. Duty', 'role' => 'duty_doctor', 'kind' => 'swap', 'note' => 'My exam'])
        ->and($ask['shift']['id'])->toBe($this->shift->id);
    $this->post($ask['answerUrl'], ['answer' => 'accept', 'version' => $ask['version']])->assertStatus(303)->assertSessionHasNoErrors();

    $row = wp11e2_mine($this->boss)['swapDecisions'][0];
    expect($row)->toMatchArray(['id' => $request->id, 'requesterName' => 'Dr. Duty', 'colleagueName' => 'Dr. Other', 'colleagueAnswer' => 'accepted', 'needsColleague' => false]);
    $this->post($row['decideUrl'], ['decision' => 'approve', 'version' => $row['version']])->assertStatus(303)->assertSessionHasNoErrors();

    expect(RosterFixtures::seat($this->shift, $this->duty))->toBeNull()
        ->and(RosterFixtures::seat($this->shift, $this->other))->not->toBeNull();
});

it('lets operations decide on AD-14, naming who takes the seat', function (): void {
    $request = SwapFixtures::ask($this->shift, $this->duty);
    AccessFixtures::signIn(AccessFixtures::staff(['OPS']));
    $row = wp11e2_plan()['swapRequests'][0];
    expect($row)->toMatchArray(['needsColleague' => true, 'colleagueName' => null, 'colleagueAnswer' => null, 'kind' => 'give_up'])
        ->and($row['decideUrl'])->toEndWith("/admin/roster/swap-requests/{$request->id}/decision");

    $this->post($row['decideUrl'], ['decision' => 'approve', 'doctor_id' => $this->other->id])->assertSessionHasErrors('reason');
    $this->post($row['decideUrl'], ['decision' => 'approve', 'reason' => 'Ill'])->assertStatus(422);
    $this->from('/admin/roster?week=2027-01-11&tab=swap_requests')->post($row['decideUrl'], ['decision' => 'approve', 'doctor_id' => $this->other->id, 'reason' => 'Ill', 'version' => $row['version']])
        ->assertStatus(303)->assertRedirect('/admin/roster?week=2027-01-11&tab=swap_requests')->assertSessionHasNoErrors();

    expect($request->refresh()->status)->toBe('approved')
        ->and(wp11e2_plan()['swapRequests'])->toBe([]);
});

it('is for staff who plan on the admin side', function (array $roles, int $status): void {
    $request = SwapFixtures::ask($this->shift, $this->duty);
    AccessFixtures::signIn(AccessFixtures::staff($roles));

    $this->post("/admin/roster/swap-requests/{$request->id}/decision", ['decision' => 'decline', 'reason' => 'No', 'version' => SwapFixtures::version($request)])->assertStatus($status);
    expect($request->refresh()->status)->toBe($status === 303 ? 'declined' : 'open');
})->with(['operations' => [['OPS'], 303], 'medical lead' => [['ML'], 303], 'admin' => [['ADM'], 303], 'finance, who has no part in it' => [['FIN'], 404]]);

it('answers a request one has no part in like one that does not exist, whatever is sent', function (): void {
    $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);
    $elsewhere = RosterFixtures::live($this->boss, [$this->duty, $this->other], '2027-01-19 08:00', '2027-01-19 12:00');
    $stranger = RosterFixtures::doctor(['DUT', 'SUP'], 'Stranger');
    RosterFixtures::live($stranger, [], '2027-01-20 08:00', '2027-01-20 12:00');

    wp11e2_as($stranger);
    foreach (["{$this->url}/{$request->id}", "{$this->url}/01900000-0000-7000-8000-000000000000"] as $url) {
        $this->postJson("{$url}/answer", [])->assertNotFound();
        $this->postJson("{$url}/answer", ['answer' => 'accept'])->assertNotFound();
        $this->postJson("{$url}/decision", [])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
    }
    $this->postJson($this->url, [])->assertNotFound();

    // The right request under the address of another shift.
    $wrong = "/console/shifts/{$elsewhere->id}/swap-requests/{$request->id}";
    wp11e2_as($this->other);
    $this->postJson("{$wrong}/answer", ['answer' => 'accept', 'version' => SwapFixtures::version($request)])->assertNotFound();
    wp11e2_as($this->duty);
    $this->deleteJson($wrong)->assertNotFound();
    wp11e2_as($this->boss);
    $this->postJson("{$wrong}/decision", ['decision' => 'decline', 'reason' => 'No'])->assertNotFound();
    expect($request->refresh()->only(['status', 'colleague_answer']))->toBe(['status' => 'open', 'colleague_answer' => 'waiting']);
});

it('refuses what the form cannot send', function (array $body, string $field): void {
    wp11e2_as($this->duty);

    $this->postJson($this->url, $body)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'no kind' => [[], 'kind'],
    'another kind' => [['kind' => 'gift'], 'kind'],
    'a swap with nobody' => [['kind' => 'swap'], 'to_doctor_id'],
    'no id' => [['kind' => 'give_up', 'to_doctor_id' => 'x'], 'to_doctor_id'],
    'a long note' => [['kind' => 'give_up', 'note' => str_repeat('a', 501)], 'note'],
]);

it('says 409 after the start with the tick stopped, for the question and for the decision', function (): void {
    $request = SwapFixtures::ask($this->shift, $this->duty);
    $this->clock->set(CarbonImmutable::parse('2027-01-17 02:00:01', 'UTC'));

    wp11e2_as($this->duty);
    $this->postJson($this->url, ['kind' => 'give_up'])->assertStatus(409)->assertJsonPath('code', 'shift_started');
    wp11e2_as($this->boss);
    $this->postJson("{$this->url}/{$request->id}/decision", ['decision' => 'approve', 'doctor_id' => $this->other->id, 'version' => SwapFixtures::version($request)])->assertStatus(409)->assertJsonPath('code', 'shift_started');
    // Nothing is offered on the pages either.
    $page = wp11e2_mine($this->boss);
    expect($page['swapDecisions'])->toBe([])
        ->and(wp11e2_mine($this->duty)['shifts'][0])->toMatchArray(['requestSwapUrl' => null])
        ->and(wp11e2_mine($this->duty)['shifts'][0]['swapRequest'])->toMatchArray(['status' => 'expired', 'withdrawUrl' => null]);
});

it('refuses a decision from an older page on both sides', function (): void {
    $request = SwapFixtures::ask($this->shift, $this->duty);
    $ops = AccessFixtures::staff(['OPS']);
    $boss = wp11e2_mine($this->boss)['swapDecisions'][0];
    AccessFixtures::signIn($ops);
    $row = wp11e2_plan()['swapRequests'][0];
    expect($row['version'])->toBe(SwapFixtures::version($request))->and($boss['version'])->toBe($row['version']);
    app(SaveShift::class)->handle($ops, $this->shift, ShiftKind::InstantGp, null, DhakaTime::fromDhaka('2027-01-17 20:00'), DhakaTime::fromDhaka('2027-01-18 04:00'), RosterFixtures::version($this->shift), 'Night');

    $body = ['decision' => 'approve', 'doctor_id' => $this->other->id, 'reason' => 'Ill'];
    foreach ([[], ['version' => $row['version']]] as $version) {
        $this->postJson($row['decideUrl'], [...$body, ...$version])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    }
    wp11e2_as($this->boss);
    $this->postJson($boss['decideUrl'], [...$body, 'version' => $boss['version']])->assertStatus(409)->assertJsonPath('code', 'stale_write');
    expect($request->refresh()->status)->toBe('open');
});

describe('what a doctor reads', function (): void {
    it('has the own request with the colleague one named, and a way to take it back', function (): void {
        expect(wp11e2_mine($this->duty)['shifts'][0])->toMatchArray(['swapRequest' => null, 'requestSwapUrl' => PublicUrl::to($this->url)]);
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other, 'My exam');

        $shift = wp11e2_mine($this->duty)['shifts'][0];
        expect($shift['swapRequest'])->toBe([
            'kind' => 'swap', 'note' => 'My exam', 'colleagueName' => 'Dr. Other', 'colleagueAnswer' => 'waiting', 'status' => 'open', 'decidedReason' => null,
            'withdrawUrl' => PublicUrl::to("{$this->url}/{$request->id}"),
        ])->and($shift['requestSwapUrl'])->toBeNull();

        $this->delete($shift['swapRequest']['withdrawUrl'])->assertStatus(303)->assertSessionHasNoErrors();
        expect(wp11e2_mine($this->duty)['shifts'][0]['requestSwapUrl'])->not->toBeNull()
            ->and(wp11e2_mine($this->other)['swapAsks'])->toBe([]);
    });

    it('has the reason of a no, never whose it was, and nothing of what staff typed for a yes', function (): void {
        $staff = AccessFixtures::staff(['OPS'], 'Planner Name');
        SwapFixtures::decline($staff, SwapFixtures::accepted($this->shift, $this->duty, $this->other), 'Nobody is free');
        $page = wp11e2_mine($this->duty);
        expect($page['shifts'][0]['swapRequest'])->toMatchArray(['status' => 'declined', 'decidedReason' => 'Nobody is free'])
            ->and(json_encode($page))->not->toContain('Planner Name')
            ->and(json_encode(wp11e2_mine($this->other)))->not->toContain('Nobody is free');

        SwapFixtures::approve($staff, SwapFixtures::accepted($this->shift, $this->duty, $this->other), reason: 'MARKER');
        expect(json_encode(wp11e2_mine($this->duty)))->not->toContain('MARKER')
            ->and(json_encode(wp11e2_mine($this->other)))->not->toContain('MARKER');
    });

    it('has the note of a colleague only while the question waits', function (Closure $end): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other, 'MARKER ill');
        expect(json_encode(wp11e2_mine($this->other)))->toContain('MARKER ill')
            ->and(json_encode(wp11e2_mine(RosterFixtures::doctor(['DUT', 'SUP'], 'Third'))))->not->toContain('MARKER');
        $end($request);

        $page = wp11e2_mine($this->other);
        expect($page['swapAsks'])->toBe([])
            ->and(json_encode($page))->not->toContain('MARKER');
    })->with([
        'answered' => [fn (DutyShiftSwapRequest $r) => SwapFixtures::answer($r, test()->other)],
        'declined' => [fn (DutyShiftSwapRequest $r) => SwapFixtures::decline(AccessFixtures::staff(['OPS']), $r, 'No')],
        'the shift started' => [fn () => test()->clock->set(CarbonImmutable::parse('2027-01-17 02:00:00', 'UTC'))],
        'cancelled' => [fn () => DB::table('duty_shifts')->where('id', test()->shift->id)->update(['status' => 'cancelled', 'cancelled_at' => '2027-01-15 05:00:00+00', 'cancelled_by' => test()->boss->user_id])],
    ]);

    it('has one answer about a colleague who cannot come, word for word the same', function (): void {
        $busy = RosterFixtures::doctor(['DUT'], 'Busy');
        RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$busy], '2027-01-17 11:00', '2027-01-17 15:00');
        $away = RosterFixtures::doctor(['DUT'], 'Away');
        DB::table('doctors')->where('id', $away->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        wp11e2_as($this->duty);

        $bodies = array_map(function (Doctor $named): array {
            $json = $this->postJson($this->url, ['kind' => 'swap', 'to_doctor_id' => $named->id])->assertUnprocessable()->json();

            return array_diff_key($json, array_flip(['request_id', 'instance']));
        }, [$busy, $away, RosterFixtures::doctor([], 'Plain'), $this->boss]);
        expect($bodies[0]['code'])->toBe('colleague_not_available')
            ->and(array_values(array_unique(array_map(json_encode(...), $bodies))))->toHaveCount(1)
            // The list of names tells nothing about the other shift of a colleague either.
            ->and(array_column(wp11e2_mine($this->duty)['colleagues'], 'name'))->toBe(['Dr. Busy', 'Dr. Other']);
    });
});

describe('what a supervisor reads', function (): void {
    it('has the open requests of the shifts they look after, also of another week, and who could take the seat', function (): void {
        SwapFixtures::ask($this->shift, $this->duty, note: 'Ill');
        $strange = RosterFixtures::live(RosterFixtures::doctor(['SUP'], 'Second boss'), [$this->other], '2027-01-16 08:00', '2027-01-16 12:00');
        SwapFixtures::ask($strange, $this->other);
        // A supervisor never decides about the own seat, and is not shown it to decide.
        SwapFixtures::ask($this->shift, $this->boss);

        $page = wp11e2_mine($this->boss, '2027-01-25');
        expect($page['swapDecisions'])->toHaveCount(1)
            ->and($page['swapDecisions'][0])->toMatchArray(['requesterName' => 'Dr. Duty', 'note' => 'Ill', 'needsColleague' => true])
            ->and(array_column($page['seatChoices'], 'name'))->toBe(['Dr. Duty', 'Dr. Other'])
            ->and($page['supervised'])->toBe([]);
    });

    it('has no way to decide before the colleague answered', function (): void {
        $request = SwapFixtures::ask($this->shift, $this->duty, $this->other);
        expect(wp11e2_mine($this->boss)['swapDecisions'][0])->toMatchArray(['colleagueAnswer' => 'waiting', 'decideUrl' => null]);

        SwapFixtures::answer($request, $this->other);
        expect(wp11e2_mine($this->boss)['swapDecisions'][0]['decideUrl'])->toBe(PublicUrl::to("{$this->url}/{$request->id}/decision"));
    });

    it('learns only that a doctor cannot come, never why or when', function (string $why): void {
        $request = SwapFixtures::ask($this->shift, $this->duty);
        if ($why === 'shift_overlap') {
            RosterFixtures::live(RosterFixtures::doctor(['SUP']), [$this->other], '2027-01-17 11:00', '2027-01-17 15:00');
        } else {
            DB::table('doctors')->where('id', $this->other->id)->update(['status' => 'suspended', 'is_bookable' => false]);
        }
        wp11e2_as($this->boss);

        $json = $this->postJson("{$this->url}/{$request->id}/decision", ['decision' => 'approve', 'doctor_id' => $this->other->id, 'version' => SwapFixtures::version($request)])->assertUnprocessable();
        expect($json->json('code'))->toBe($why)
            ->and($json->json())->not->toHaveKeys(['times', 'doctorId'])
            ->and($json->getContent())->not->toContain('11:00')->not->toContain('2027-01-17');
    })->with(['shift_overlap', 'doctor_not_available']);
});

describe('what operations read', function (): void {
    it('has the open requests of every coming shift, soonest first, on that tab only', function (): void {
        SwapFixtures::ask($this->shift, $this->duty, note: 'MARKER');
        $soon = RosterFixtures::live($this->boss, [$this->other], '2027-01-16 08:00', '2027-01-16 12:00');
        SwapFixtures::ask($soon, $this->other);
        $late = RosterFixtures::live($this->boss, [$this->other], '2027-02-16 08:00', '2027-02-16 12:00');
        SwapFixtures::ask($late, $this->other);
        AccessFixtures::signIn(AccessFixtures::staff(['OPS']));

        expect(array_column(array_column(wp11e2_plan()['swapRequests'], 'shift'), 'id'))->toBe([$soon->id, $this->shift->id, $late->id])
            ->and(wp11e2_plan('')['swapRequests'])->toBe([])
            ->and(json_encode(wp11e2_plan('')))->not->toContain('MARKER');
    });

    it('is told the times in the way, once', function (): void {
        CalendarFixtures::everyDay($this->other->id, '09:00', '11:00');
        DB::transaction(fn () => app(ReconcileSlots::class)->handle($this->other->id));
        CalendarFixtures::book(CalendarFixtures::slotAt($this->other->id, '2027-01-17 09:30'));
        $request = SwapFixtures::ask($this->shift, $this->duty);
        AccessFixtures::signIn(AccessFixtures::staff(['OPS']));

        $json = $this->postJson("/admin/roster/swap-requests/{$request->id}/decision", ['decision' => 'approve', 'doctor_id' => $this->other->id, 'reason' => 'Ill', 'version' => SwapFixtures::version($request)])->assertUnprocessable();
        expect($json->json('code'))->toBe('slot_clash')
            ->and($json->json('times.0.startsAt'))->toBe('2027-01-17T09:30:00+06:00');
    });

    it('cannot decide the own request with the staff login of the same person', function (): void {
        $staff = AccessFixtures::staff(['OPS'], bmdc: $this->duty->bmdc_number);
        $request = SwapFixtures::ask($this->shift, $this->duty);
        AccessFixtures::signIn($staff);

        expect(wp11e2_plan()['swapRequests'][0]['decideUrl'])->toBeNull();
        $this->postJson("/admin/roster/swap-requests/{$request->id}/decision", ['decision' => 'approve', 'doctor_id' => $this->other->id, 'reason' => 'Mine'])->assertForbidden();
    });
});
