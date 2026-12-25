<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Foundation\Models\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\AccountsPagesContract;
use Tests\Support\ActingFor;
use Tests\Support\FactorsFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;

/*
 * plan-WP-08 decisions 20 and 45 (NFR-02, PA-91): "Who opened my record" on the page and in the app: the own person and
 * the dependants the viewer manages, who opened it as a role and a display label, and nothing more.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

const ALP_PAGE = '/app/account/access-log';

/** One opening of $person's record by $viewer, $minutes ago. @return string the row id */
function alpRow(Person $person, User $viewer, string $basis = 'acting_for', string $role = 'CG', int $minutes = 10): string
{
    $id = strtolower((string) Str::uuid7());
    DB::table('access_logs')->insert([
        'id' => $id, 'occurred_at' => CarbonImmutable::now()->subMinutes($minutes)->format('Y-m-d H:i:s.uP'), 'user_id' => $viewer->id, 'role' => $role,
        'person_id' => $person->id, 'subject_type' => 'vault_items', 'subject_id' => strtolower((string) Str::uuid7()), 'basis' => $basis,
        'emergency_access_id' => $basis === 'emergency' ? EmergencyAccess::factory()->create(['user_id' => $viewer->id, 'person_id' => $person->id])->id : null, 'ip' => '203.0.113.7',
    ]);

    return $id;
}

/** Karim with his daughter Tuni, whom his brother Rafiq manages too. @return array{karim: User, karimP: Person, rafiq: User, rafiqP: Person, tuni: Person} */
function alpFamily(): array
{
    [$karim, $karimP] = PeopleFixtures::patient('Karim Ali');
    [$rafiq, $rafiqP] = PeopleFixtures::patient('Rafiq Ali');
    $group = PeopleFixtures::group($karimP);
    PeopleFixtures::adult($group, $rafiqP);

    return compact('karim', 'karimP', 'rafiq', 'rafiqP') + ['tuni' => PeopleFixtures::dependant($group, 'Tuni')];
}

it('lists who opened the own record and a dependant\'s, the newest first, with exactly the props of the contract', function (): void {
    $f = alpFamily();
    $caregiver = ActingFor::asCaregiver($f['karimP'], ['prescriptions']);
    DB::table('persons')->where('user_id', $caregiver->id)->update(['display_name' => 'Nasrin']);
    $old = alpRow($f['tuni'], $f['rafiq'], role: 'FAD', minutes: 60);
    $new = alpRow($f['karimP'], $caregiver, minutes: 5);
    PeopleFixtures::web($f['karim']);

    [$component, $props] = PeopleFixtures::page(ALP_PAGE);

    expect($component)->toBe('patient/account/access-log')
        ->and(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and($props['people'])->toBe([['personId' => $f['karimP']->id, 'name' => 'Karim Ali'], ['personId' => $f['tuni']->id, 'name' => 'Tuni']])
        ->and($props['filters'])->toBe(['person' => null])
        ->and($props['entries']['data'])->toBe([
            ['id' => $new, 'occurredAt' => CarbonImmutable::now()->subMinutes(5)->utc()->toIso8601ZuluString(), 'person' => ['personId' => $f['karimP']->id, 'name' => 'Karim Ali'],
                'viewerLabel' => 'Nasrin', 'viewerRole' => 'CG', 'basis' => 'acting_for', 'reviewedAt' => null],
            ['id' => $old, 'occurredAt' => CarbonImmutable::now()->subMinutes(60)->utc()->toIso8601ZuluString(), 'person' => ['personId' => $f['tuni']->id, 'name' => 'Tuni'],
                'viewerLabel' => 'Rafiq Ali', 'viewerRole' => 'FAD', 'basis' => 'acting_for', 'reviewedAt' => null],
        ]);
});

it('answers the app: /me for the own person, /profiles for a dependant', function (): void {
    $f = alpFamily();
    $mine = alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD');
    $hers = alpRow($f['tuni'], $f['rafiq'], role: 'FAD');
    $app = PeopleFixtures::app($f['karim']);

    $me = PeopleFixtures::api('GET', '/api/v1/me/access-log', headers: $app)->assertOk();
    $tuni = PeopleFixtures::api('GET', "/api/v1/profiles/{$f['tuni']->id}/access-log", headers: $app)->assertOk();

    expect($me->json('data'))->toBe([[
        'id' => $mine, 'occurred_at' => CarbonImmutable::now()->subMinutes(10)->utc()->toIso8601ZuluString(), 'person_id' => $f['karimP']->id,
        'viewer_label' => 'Rafiq Ali', 'viewer_role' => 'FAD', 'basis' => 'share', 'reviewed_at' => null,
    ]])
        ->and(array_column($tuni->json('data'), 'id'))->toBe([$hers])
        ->and(array_keys($me->json()))->toBe(['data', 'meta', 'links'])
        ->and($me->headers->get('Cache-Control'))->toContain('no-store')
        ->and($tuni->headers->get('Cache-Control'))->toContain('no-store');
});

it('leaves out the person\'s own openings', function (): void {
    $f = alpFamily();
    alpRow($f['karimP'], $f['karim'], 'own', 'PAT');
    // Whatever basis was written: the person is not "someone else".
    alpRow($f['karimP'], $f['karim'], 'acting_for', 'FAD');
    $other = alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD');
    PeopleFixtures::web($f['karim']);

    [, $props] = PeopleFixtures::page(ALP_PAGE);

    expect(array_column($props['entries']['data'], 'id'))->toBe([$other]);
});

it('lists every basis and marks an emergency opening', function (): void {
    $f = alpFamily();
    $doctor = FactorsFixtures::user(['DOC']);
    foreach (['consult', 'emergency', 'partner_order', 'staff_permission'] as $i => $basis) {
        alpRow($f['karimP'], $doctor, $basis, 'DOC', $i + 1);
    }
    PeopleFixtures::web($f['karim']);

    [$component, $props] = PeopleFixtures::page(ALP_PAGE);

    expect(AccountsPagesContract::mismatches($component, $props))->toBe([])
        ->and(array_column($props['entries']['data'], 'basis'))->toBe(['consult', 'emergency', 'partner_order', 'staff_permission']);
});

it('shows a viewer by role and label only: no phone, no address of the device, no item, no user id', function (string $kind): void {
    $f = alpFamily();
    $viewer = FactorsFixtures::user([$kind]);
    alpRow($f['karimP'], $viewer, 'staff_permission', $kind);
    PeopleFixtures::web($f['karim']);
    $row = DB::table('access_logs')->sole();

    [$component, $props] = PeopleFixtures::page(ALP_PAGE);
    expect(AccountsPagesContract::mismatches($component, $props))->toBe([]);
    $app = PeopleFixtures::api('GET', '/api/v1/me/access-log', headers: PeopleFixtures::app($f['karim']))->assertOk();

    foreach ([(string) json_encode($props['entries']['data']), (string) json_encode($app->json('data'))] as $shown) {
        expect($shown)->not->toContain((string) $viewer->phone_enc)
            ->not->toContain('203.0.113.7')
            ->not->toContain((string) $row->subject_id)
            ->not->toContain('vault_items')
            ->not->toContain($viewer->id)
            // Nor the end of it, which a staff trail shows for an account nobody names.
            ->not->toContain(substr($viewer->id, -8));
        // The last digits, as a masked number would show them. Ids and times hold any three digits by chance, so without them.
        expect(preg_replace('/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|\d{4}-\d{2}-\d{2}T[0-9:.]+(Z|\+\d{2}:\d{2})/', '', $shown))
            ->not->toContain(substr((string) $viewer->phone_enc, -3));
    }
    // Nobody names this account, so the role stands alone.
    expect($props['entries']['data'][0]['viewerLabel'])->toBeNull()
        ->and($app->json('data.0.viewer_label'))->toBeNull()
        ->and($app->json('data.0.viewer_role'))->toBe($kind)
        ->and($props['entries']['data'][0]['viewerRole'])->toBe($kind);
})->with(['OPS', 'DOC']);

it('filters on one person, and answers 404 for a person the viewer does not manage', function (): void {
    $f = alpFamily();
    alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD');
    $hers = alpRow($f['tuni'], $f['rafiq'], role: 'FAD');
    [, $strangerP] = PeopleFixtures::patient('Stranger');
    alpRow($strangerP, $f['rafiq'], 'share', 'FAD');
    PeopleFixtures::web($f['karim']);

    [, $props] = PeopleFixtures::page(ALP_PAGE."?filter[person]={$f['tuni']->id}");
    expect(array_column($props['entries']['data'], 'id'))->toBe([$hers])->and($props['filters'])->toBe(['person' => $f['tuni']->id]);

    foreach ([$strangerP->id, $f['rafiqP']->id, strtolower((string) Str::uuid7()), 'tuni'] as $id) {
        PeopleFixtures::visit(ALP_PAGE."?filter[person]={$id}")->assertNotFound();
    }
});

it('offers a manager without the permission to act for others nobody else on the caregivers page', function (): void {
    $f = alpFamily();
    ActingFor::asCaregiver($f['tuni'], ['bookings']);
    DB::table('user_roles')->where('user_id', $f['rafiq']->id)->whereIn('role_id', DB::table('roles')->select('id')->where('code', 'FAD'))->update(['revoked_at' => CarbonImmutable::now()]);
    PeopleFixtures::web($f['rafiq']);

    [, $props] = PeopleFixtures::page('/app/caregivers');

    expect($props['given'])->toBe([])->and(array_column($props['people'], 'personId'))->toBe([$f['rafiqP']->id]);
});

it('shows a manager without the permission to act for others their own log alone, on the page as in the app', function (): void {
    $f = alpFamily();
    alpRow($f['tuni'], $f['karim'], role: 'FAD');
    $own = alpRow($f['rafiqP'], $f['karim'], 'share', 'FAD');
    DB::table('user_roles')->where('user_id', $f['rafiq']->id)->whereIn('role_id', DB::table('roles')->select('id')->where('code', 'FAD'))->update(['revoked_at' => CarbonImmutable::now()]);
    PeopleFixtures::api('GET', "/api/v1/profiles/{$f['tuni']->id}/access-log", headers: PeopleFixtures::app($f['rafiq']))->assertNotFound();
    PeopleFixtures::web($f['rafiq']);

    [, $props] = PeopleFixtures::page(ALP_PAGE);

    expect(array_column($props['entries']['data'], 'id'))->toBe([$own])
        ->and($props['people'])->toBe([['personId' => $f['rafiqP']->id, 'name' => 'Rafiq Ali']]);
    PeopleFixtures::visit(ALP_PAGE."?filter[person]={$f['tuni']->id}")->assertNotFound();
});

it('never shows a caregiver, a sharer or a stranger the log of the person', function (string $who): void {
    $f = alpFamily();
    [$salma] = PeopleFixtures::patient('Salma Ali');
    PeopleFixtures::share($f['karimP'], $salma, ['profile', 'vault_all']);
    alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD');
    $caller = match ($who) {
        'a caregiver' => ActingFor::asCaregiver($f['karimP'], ['bookings', 'consults', 'prescriptions', 'vault_all', 'payments', 'act_for']),
        'a sharer' => $salma,
        'a stranger' => PeopleFixtures::patient('Stranger')[0],
    };

    PeopleFixtures::web($caller);
    [, $props] = PeopleFixtures::page(ALP_PAGE);
    expect($props['entries']['data'])->toBe([])->and(array_column($props['people'], 'personId'))->not->toContain($f['karimP']->id);
    PeopleFixtures::visit(ALP_PAGE."?filter[person]={$f['karimP']->id}")->assertNotFound();
    PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}/access-log", headers: PeopleFixtures::app($caller))->assertNotFound();
})->with(['a caregiver', 'a sharer', 'a stranger']);

it('lets no other account kind and no guest in', function (string $role): void {
    $f = alpFamily();
    if ($role === 'guest') {
        $this->get(ALP_PAGE)->assertRedirect('/app/sign-in');
        PeopleFixtures::api('GET', '/api/v1/me/access-log')->assertUnauthorized();

        return;
    }
    $caller = FactorsFixtures::user([$role]);
    PeopleFixtures::web($caller);
    expect(PeopleFixtures::visit(ALP_PAGE)->getStatusCode())->toBeIn([302, 303, 403, 404]);
    $headers = ['Authorization' => 'Bearer '.FlowsFixtures::bareToken($caller, ['app:patient'])];
    foreach (['/api/v1/me/access-log', "/api/v1/profiles/{$f['karimP']->id}/access-log"] as $url) {
        expect(PeopleFixtures::api('GET', $url, headers: $headers)->getStatusCode())->toBeIn([403, 404]);
    }
})->with(['guest', 'OPS', 'DOC']);

it('pages the list and never repeats or skips a row of one moment', function (): void {
    $f = alpFamily();
    $ids = array_map(fn (int $i): string => alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD', intdiv($i, 3)), range(0, 6));
    $app = PeopleFixtures::app($f['karim']);
    $seen = [];
    $url = '/api/v1/me/access-log?limit=2';
    for ($pages = 0; $url !== null && $pages < 10; $pages++) {
        $answer = PeopleFixtures::api('GET', $url, headers: $app)->assertOk();
        $seen = [...$seen, ...array_column($answer->json('data'), 'id')];
        $url = $answer->json('links.next');
    }

    expect($pages)->toBe(4)->and($seen)->toHaveCount(7)->and($seen)->toEqualCanonicalizing($ids);
});

it('reads a page of many viewers in the same number of queries as a page of one', function (): void {
    $f = alpFamily();
    alpRow($f['karimP'], $f['rafiq'], 'share', 'FAD');
    PeopleFixtures::web($f['karim']);
    $count = function (): int {
        PeopleFixtures::visit(ALP_PAGE)->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        PeopleFixtures::visit(ALP_PAGE)->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $count();
    foreach (range(1, 6) as $i) {
        alpRow($f['karimP'], PeopleFixtures::patient("Viewer {$i}")[0], 'share', 'FAD', $i);
    }

    expect($count())->toBe($one);
    [, $props] = PeopleFixtures::page(ALP_PAGE);
    expect(array_column($props['entries']['data'], 'viewerLabel'))->toContain('Viewer 1', 'Viewer 6', 'Rafiq Ali');
});

it('shows the opening a real read of the record writes', function (): void {
    $f = alpFamily();
    PeopleFixtures::share($f['karimP'], $f['rafiq'], ['profile', 'prescriptions']);
    PeopleFixtures::api('GET', "/api/v1/profiles/{$f['karimP']->id}", headers: PeopleFixtures::app($f['rafiq']))->assertOk();

    $log = PeopleFixtures::api('GET', '/api/v1/me/access-log', headers: PeopleFixtures::app($f['karim']))->assertOk();

    expect($log->json('data'))->toHaveCount(1)
        ->and($log->json('data.0.viewer_label'))->toBe('Rafiq Ali')
        ->and($log->json('data.0.basis'))->toBe('share');
});
