<?php

declare(strict_types=1);

use App\Core\RuleSets\RuleSetKind;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\DangerSignCheck;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\LostStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BookingFixtures;
use Tests\Support\BookingPagesContract;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\RuleSetFixtures;

uses(RefreshDatabase::class);

/*
 * The emergency page (PA-25, plan-WP-12 decisions 8 and 9): 999 first and always, the helplines, the hospitals of one place, and
 * "I am safe", which goes home and never back into a booking.
 */

beforeEach(function (): void {
    $this->clock = FlowsFixtures::boot();
    BookingFixtures::shop();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->home = (string) $this->person->upazila_id;
    $this->away = (string) DB::table('areas')->where('level', 'upazila')->where('id', '<>', $this->home)->orderBy('code')->value('id');
    RuleSetFixtures::activeSet(RuleSetKind::Hospitals, [
        ['upazila_id' => $this->home, 'name_en' => 'Clinic at home', 'has_emergency' => false, 'sort' => 1],
        ['upazila_id' => $this->home, 'name_en' => 'Hospital at home', 'has_emergency' => true, 'sort' => 2],
        ['upazila_id' => $this->away, 'name_en' => 'Hospital away', 'sort' => 1],
    ]);
    RuleSetFixtures::activeSet(RuleSetKind::Helplines);
    PeopleFixtures::web($this->user);
});

/** @return array<string, mixed> */
function wp12a_a_emergency(string $query = '', ?Person $person = null): array
{
    [$component, $props] = PeopleFixtures::page('/app/people/'.($person ?? test()->person)->id.'/emergency'.$query);
    expect($component)->toBe('patient/booking/emergency')
        ->and(BookingPagesContract::mismatchesFor($component, $props))->toBe([]);

    return $props;
}

function wp12a_a_tick(): TestResponse
{
    $personId = test()->person->id;

    return PeopleFixtures::form('post', "/app/people/{$personId}/danger-checks", [
        'version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => [RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns)],
    ], "/app/people/{$personId}/book")->assertStatus(303);
}

/** @param  array<string, mixed>  $data */
function wp12a_a_leave(string $checkId, array $data = ['to' => 'left']): TestResponse
{
    $personId = test()->person->id;

    return PeopleFixtures::form('post', "/app/people/{$personId}/danger-checks/{$checkId}/left", $data, "/app/people/{$personId}/emergency");
}

/** A check of this login for this person that ended as told. */
function wp12a_a_check(User $user, string $personId, string $outcome = 'emergency_shown'): string
{
    return DangerSignCheck::factory()->create([
        'person_id' => $personId, 'checked_by_user_id' => $user->id, 'rule_set_id' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns),
        'outcome' => $outcome, 'emergency_shown_at' => $outcome === 'clear' ? null : now(), 'created_at' => now(), 'continued_to' => null,
    ])->id;
}

it('makes the browser forget the questions after a yes, so the back key asks the server and not its memory', function (): void {
    $history = fn (string $page): bool => PeopleFixtures::visit("/app/people/{$this->person->id}/{$page}")->viewData('page')['clearHistory'] ?? false;
    expect($history('book'))->toBeFalse();
    wp12a_a_tick();

    // Else "You have answered the danger questions. Go on" stands there again: the page as it was before the yes.
    expect($history('emergency'))->toBeTrue()->and($history('book'))->toBeFalse()
        ->and(PeopleFixtures::page("/app/people/{$this->person->id}/book")[1]['clearUntil'])->toBeNull();
});

it('shows 999, the helplines and the hospitals of the home, those with an emergency room first', function (): void {
    $props = wp12a_a_emergency();

    expect($props['help']['number'])->toBe('999')
        ->and($props['help']['helplines'])->not->toBe([])
        ->and(array_column($props['help']['hospitals'], 'nameEn'))->toBe(['Hospital at home', 'Clinic at home'])
        ->and($props['place']['id'])->toBe($this->home)
        ->and($props['homeUrl'])->toBe('/app')
        ->and($props['areasUrl'])->toBe('/api/v1/emergency-help/areas')
        ->and($props['leftUrl'])->toBeNull();
});

it('works outside the served area and with no list at all', function (): void {
    BookingFixtures::upazila(covered: false);
    DB::table('rule_sets')->where('status', 'active')->update(['status' => 'retired']);
    $props = wp12a_a_emergency();

    expect($props['help'])->toBe(['number' => '999', 'helplines' => [], 'hospitals' => []])
        ->and($props['place']['id'])->toBe($this->home);
});

it('shows another place that was asked for, and the home for a place that does not exist', function (): void {
    $away = wp12a_a_emergency("?upazila={$this->away}");
    expect(array_column($away['help']['hospitals'], 'nameEn'))->toBe(['Hospital away'])->and($away['place']['id'])->toBe($this->away);

    foreach (['?upazila=not-an-id', '?upazila='.Str::uuid7(), '?upazila=', '?upazila[]=x'] as $unknown) {
        expect(wp12a_a_emergency($unknown)['place']['id'])->toBe($this->home);
    }
});

it('shows a person without an area 999 and the helplines', function (): void {
    DB::table('persons')->where('id', $this->person->id)->update(['upazila_id' => null]);
    $props = wp12a_a_emergency();

    expect($props['place'])->toBeNull()->and($props['help']['hospitals'])->toBe([])->and($props['help']['helplines'])->not->toBe([]);
});

it('tells a caregiver without the right to act nothing about the home, until they pick a place', function (): void {
    PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings']));
    $props = wp12a_a_emergency();
    expect($props['place'])->toBeNull()
        ->and($props['help']['number'])->toBe('999')
        ->and($props['help']['helplines'])->not->toBe([])
        ->and($props['help']['hospitals'])->toBe([])
        ->and((string) json_encode($props))->not->toContain($this->home)
        ->and($props['barName'])->toBe($this->person->display_name)
        // The same for a place that does not exist: nothing says that there is a home.
        ->and(wp12a_a_emergency('?upazila='.Str::uuid7())['place'])->toBeNull()
        ->and(wp12a_a_emergency("?upazila={$this->away}")['place']['id'])->toBe($this->away);
});

it('shows a caregiver who may act for the person the hospitals of the home', function (): void {
    PeopleFixtures::web(BookingFixtures::caregiver($this->person, ['bookings', 'act_for']));

    expect(wp12a_a_emergency()['place']['id'])->toBe($this->home);
});

describe('"I am safe"', function (): void {
    it('is offered on the visit right after the own tick and on no later one', function (): void {
        wp12a_a_tick();
        $check = DangerSignCheck::query()->sole();

        expect(wp12a_a_emergency()['leftUrl'])->toBe("/app/people/{$this->person->id}/danger-checks/{$check->id}/left")
            ->and(wp12a_a_emergency()['leftUrl'])->toBeNull();
    });

    it('is not offered on the page of another person', function (): void {
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        wp12a_a_tick();

        expect(wp12a_a_emergency('', $child)['leftUrl'])->toBeNull();
    });

    it('goes home, writes it once, and opens no way into a booking', function (): void {
        $check = wp12a_a_check($this->user, $this->person->id);
        wp12a_a_leave($check)->assertStatus(303)->assertRedirect('/app');
        // A double press.
        wp12a_a_leave($check)->assertStatus(303)->assertRedirect('/app');
        [, $start] = PeopleFixtures::page("/app/people/{$this->person->id}/book");

        expect(DangerSignCheck::query()->sole()->continued_to)->toBe('left')
            ->and(DB::table('audit_logs')->where('action', 'danger_check.left')->count())->toBe(1)
            ->and($start['clearUntil'])->toBeNull();
    });

    it('knows only the own emergency of this person: everything else is one and the same 404', function (): void {
        $caregiver = BookingFixtures::caregiver($this->person, ['bookings']);
        $child = BookingFixtures::child($this->person);
        PeopleFixtures::sync($this->person);
        PeopleFixtures::web($this->user);
        $sent = function (string $id): array {
            $answer = wp12a_a_leave($id);

            return [$answer->status(), str_replace($id, '<id>', (string) $answer->getContent())];
        };
        $unknown = $sent((string) Str::uuid7());

        expect($unknown[0])->toBe(404)
            ->and($sent(wp12a_a_check($caregiver, $this->person->id)))->toBe($unknown)
            ->and($sent(wp12a_a_check($this->user, $child->id)))->toBe($unknown)
            ->and($sent(wp12a_a_check($this->user, $this->person->id, 'clear')))->toBe($unknown)
            ->and(DangerSignCheck::query()->whereNotNull('continued_to')->count())->toBe(0);
    });

    it('takes no other word than left', function (): void {
        $check = wp12a_a_check($this->user, $this->person->id);
        $answer = wp12a_a_leave($check, ['to' => 'booking']);

        expect(PeopleFixtures::errors($answer))->toHaveKey('to')->and(DangerSignCheck::query()->sole()->continued_to)->toBeNull();
    });
});

it('tells the pages of a patient when their session ends, so the window of the session can open there', function (): void {
    $minutes = app(SettingsService::class)->int('sessions.patient_web_idle_minutes');

    foreach (['book', 'emergency'] as $path) {
        // Read from the page itself: PeopleFixtures::page() leaves the shared props out.
        $page = PeopleFixtures::visit("/app/people/{$this->person->id}/{$path}")->assertOk()->viewData('page');
        expect($page['props']['sessionTimeout'])->toBe([
            'idleMinutes' => $minutes, 'warnBeforeSeconds' => 120, 'keepaliveUrl' => '/session/keepalive', 'signOutUrl' => '/sign-out',
        ]);
    }
});

it('leads a tick of an ended session to the sign-in page of the patient and stores nothing', function (): void {
    $tick = [
        'version' => RuleSetFixtures::currentActiveSet(RuleSetKind::DangerSigns), 'signs' => [RuleSetFixtures::activeEntryId(RuleSetKind::DangerSigns)],
    ];
    $this->clock->advance('PT'.app(SettingsService::class)->int('sessions.patient_web_idle_minutes').'M');

    $this->post("/app/people/{$this->person->id}/danger-checks", $tick)->assertRedirect('/app/sign-in');

    $this->assertGuest();
    // The tick was not stored, and the sign-in page says so.
    expect(session(WebSignIn::NOTICE))->toBe(LostStep::NOTICE)
        ->and(json_encode(session()->all()))->not->toContain($tick['signs'][0])
        ->and(DangerSignCheck::query()->count())->toBe(0);
});
