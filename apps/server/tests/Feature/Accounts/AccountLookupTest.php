<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Core\People\Contracts\WayBack;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\StaffLookups;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Models\DeviceSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-08 decision 36: AD-09, the patient account look-up of operations (FR-ACC-13, FR-ACC-14).
 * - GET /admin/accounts is the empty form. POST /admin/accounts/search { phone, reason } looks up by exact phone, among
 *   patient accounts only, and leads (303) to GET /admin/accounts/lookups/{lookup}: a short-lived id of this session
 *   that holds no phone (Support\StaffLookups). The phone and the reason never sit in a URL.
 * - A number held by a doctor, partner or staff account, or by nobody, answers exactly like no match.
 * - The result: name, status, dates, devices, open data requests and the family composition, read-only. No clinical data.
 * - Limited as a look-up (`patient_lookup`, shared with the account history), counted per day, the admins told above
 *   `accounts.patient_lookup_daily_alert`.
 * - Lock (WP-07 LockAccount), unlock (ADM) and sign-out of every device, each with a reason, on patient accounts only.
 * - The record history (type `account`) opens only from a live look-up, and is logged, counted and limited like one.
 */

const ACCOUNT_LOOKUP_REASON = 'The patient called about a locked account';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A staff login on the admin surface (a real web device session). */
function accountLookupStaff(string $role = 'OPS', string $name = 'Sadia Support'): User
{
    $staff = AccessFixtures::staff([$role], $name);
    AccessFixtures::signIn($staff, stepUp: false);

    return $staff;
}

/** @return TestResponse<Response> the search as the page posts it (an Inertia form) */
function accountLookupSearch(mixed $test, string $phone, string $reason = ACCOUNT_LOOKUP_REASON): TestResponse
{
    $response = $test->withHeaders(SettingsFixtures::inertia('http://localhost/admin/accounts'))->post('/admin/accounts/search', ['phone' => $phone, 'reason' => $reason]);
    $test->flushHeaders();

    return $response;
}

/** The path a search led to. */
function accountLookupPath(TestResponse $search): string
{
    $search->assertStatus(303);

    return (string) parse_url((string) $search->headers->get('Location'), PHP_URL_PATH);
}

/** @return array<string, mixed> the own props of the look-up page at $url */
function accountLookupPage(mixed $test, string $url): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $test->flushHeaders();
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/accounts/lookup');

    // The page's own props (types/admin-pages.d.ts AccountLookupPageProps), without the shared ones of every page.
    return array_intersect_key($response->json('props'), array_flip(['searched', 'account', 'actions']));
}

/** @return array<string, list<string>> uri (with its method) => its middleware, for the AD-09 routes */
function accountLookupRoutes(): array
{
    $found = [];
    foreach (Route::getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'admin/accounts')) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found[$method.' '.$route->uri()] = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
            }
        }
    }
    ksort($found);

    return $found;
}

it('has the eight AD-09 routes, each signed in on the admin surface, behind its key and its limiter', function (): void {
    $routes = accountLookupRoutes();
    $expected = [
        'GET admin/accounts' => ['can:accounts.patient_lookup', 'throttle:api'],
        'GET admin/accounts/lookups/{lookup}' => ['can:accounts.patient_lookup', 'throttle:api'],
        'GET admin/accounts/lookups/{lookup}/history' => ['can:accounts.patient_lookup', 'throttle:patient_lookup'],
        'POST admin/accounts/lookups/{lookup}/lock-for-return' => ['can:foundation.users.unlock', 'throttle:api'],
        'POST admin/accounts/search' => ['can:accounts.patient_lookup', 'throttle:patient_lookup'],
        'POST admin/accounts/{user}/lock' => ['can:foundation.users.lock', 'throttle:api'],
        'POST admin/accounts/{user}/sign-out-all' => ['can:accounts.patient_lookup', 'throttle:api'],
        'POST admin/accounts/{user}/unlock' => ['can:foundation.users.unlock', 'throttle:api'],
    ];

    expect(array_keys($routes))->toBe(array_keys($expected));
    foreach ($expected as $route => $own) {
        expect($routes[$route])->toContain('web', 'auth', 'device-session', 'surface:admin', 'idle', ...$own)
            // One key and one limiter each: no second, weaker one beside it.
            ->and(array_values(array_filter($routes[$route], fn (string $m): bool => str_starts_with($m, 'can:') || str_starts_with($m, 'throttle:'))))->toEqualCanonicalizing($own);
    }
});

it('shows the empty form before any search', function (): void {
    accountLookupStaff();

    $props = accountLookupPage($this, '/admin/accounts');

    expect($props['searched'])->toBeFalse()
        ->and($props['account'])->toBeNull()
        ->and($props['actions']['search'])->toEndWith('/admin/accounts/search')
        ->and($props['actions']['phoneMoves'])->toEndWith('/admin/phone-moves')
        ->and(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0);
});

it('refuses every caller without the key, on the form, the search and the result', function (string $who): void {
    [$patient] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;
    match ($who) {
        'a finance officer' => accountLookupStaff('FIN'),
        'a content editor' => accountLookupStaff('CE'),
        'a patient' => PeopleFixtures::web($patient),
        default => null,
    };

    $answers = [
        $this->get('/admin/accounts'),
        $this->post('/admin/accounts/search', ['phone' => $phone, 'reason' => ACCOUNT_LOOKUP_REASON]),
        $this->get('/admin/accounts/lookups/'.str_repeat('a', 40)),
        $this->get('/admin/accounts/lookups/'.str_repeat('a', 40).'/history'),
        $this->post("/admin/accounts/{$patient->id}/sign-out-all", ['reason' => ACCOUNT_LOOKUP_REASON]),
        $this->post("/admin/accounts/{$patient->id}/lock", ['reason' => ACCOUNT_LOOKUP_REASON]),
    ];

    foreach ($answers as $answer) {
        // A guest and a patient are sent to the admin sign-in; staff without the key get 403. Never the page.
        expect($answer->status())->toBeIn($who === 'a finance officer' || $who === 'a content editor' ? [403] : [302, 401, 403]);
        if ($answer->status() === 302) {
            expect((string) $answer->headers->get('Location'))->not->toContain('/admin/accounts');
        }
    }
    expect(DB::table('audit_logs')->whereIn('action', [...StaffLookups::COUNTED, 'account.locked', 'account.signed_out_all'])->count())->toBe(0)
        ->and(DB::table('access_logs')->count())->toBe(0)
        ->and(User::query()->findOrFail($patient->id)->status)->toBe('active');
})->with(['a finance officer', 'a content editor', 'a patient', 'a guest']);

it('finds a patient by the exact phone and shows the account, with the reason on the audit row and no phone in any URL', function (): void {
    $staff = accountLookupStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum', '1990-04-12');
    $phone = (string) $patient->phone_enc;
    DB::table('users')->where('id', $patient->id)->update(['last_login_at' => '2027-01-14 03:00:00+00']);
    DeviceSession::factory()->count(2)->create(['user_id' => $patient->id]);
    DeviceSession::factory()->create(['user_id' => $patient->id, 'revoked_at' => $this->clock->now()]);
    DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $patient->id, 'type' => 'correction', 'status' => 'received']);
    DataRightsRequest::factory()->create(['person_id' => $person->id, 'requested_by' => $patient->id, 'type' => 'correction', 'status' => 'done', 'closed_at' => $this->clock->now()]);

    $search = accountLookupSearch($this, $phone);
    $path = accountLookupPath($search);

    // The address holds an id and nothing else: no phone, no reason, no query.
    expect($path)->toMatch('#\A/admin/accounts/lookups/[A-Za-z0-9]{40}\z#')
        ->and((string) $search->headers->get('Location'))->not->toContain('?')
        ->and((string) $search->headers->get('Location'))->not->toContain(substr($phone, -6))
        ->and((string) $search->headers->get('Location'))->not->toContain('locked');

    $props = accountLookupPage($this, $path);
    $account = $props['account'];
    expect($props['searched'])->toBeTrue()
        ->and(array_keys($account))->toEqualCanonicalizing(['userId', 'personId', 'name', 'phoneMasked', 'kind', 'status', 'createdAt', 'lastSignInAt', 'deviceCount', 'openDataRequests', 'families',
            'removedDependants', 'leftNumberAt', 'leftNumberBy', 'lock', 'switchedOffUntil', 'actions'])
        ->and($account['switchedOffUntil'])->toBeNull()
        ->and($account['userId'])->toBe($patient->id)
        ->and($account['name'])->toBe('Rahima Begum')
        ->and($account['phoneMasked'])->toEndWith(substr($phone, -3))
        ->and($account['phoneMasked'])->not->toContain(substr($phone, -6))
        ->and($account['kind'])->toBe('patient')
        ->and($account['status'])->toBe('active')
        ->and($account['createdAt'])->toBeString()
        ->and($account['lastSignInAt'])->toStartWith('2027-01-14T09:00:00')
        ->and($account['deviceCount'])->toBe(2)
        ->and($account['openDataRequests'])->toBe(1)
        ->and($account['families'])->toBe([])
        ->and(array_keys($account['actions']))->toEqualCanonicalizing(['lock', 'unlock', 'lockForReturn', 'signOutAll', 'history'])
        ->and($account['actions']['lock'])->toEndWith("/admin/accounts/{$patient->id}/lock")
        // OPS does not hold the unlock key, and the account is not locked.
        ->and($account['actions']['unlock'])->toBeNull()
        ->and($account['actions']['signOutAll'])->toEndWith("/admin/accounts/{$patient->id}/sign-out-all")
        ->and($account['actions']['history'])->toEndWith($path.'/history');

    // Nothing of the page is the full number, the birth date or any other profile field.
    $all = json_encode($props);
    expect($all)->not->toContain(substr($phone, -6))
        ->and($all)->not->toContain('1990-04-12')
        ->and($all)->not->toContain(ACCOUNT_LOOKUP_REASON);

    // Written once, by the POST: the audit row with the reason, the access row, the count. The GET wrote nothing.
    $audit = AccessFixtures::audits(StaffLookups::SEARCHED_ACCOUNT);
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($staff->id)
        ->and($audit[0]->subject_id)->toBe($patient->id)
        ->and($audit[0]->reason)->toBe(ACCOUNT_LOOKUP_REASON)
        ->and(DB::table('access_logs')->where('user_id', $staff->id)->where('person_id', $person->id)->where('basis', 'staff_permission')->count())->toBe(1)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('shows the family composition read-only: names, roles, relationships and dates of every group the person is in', function (): void {
    accountLookupStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    $own = PeopleFixtures::group($person);
    PeopleFixtures::dependant($own, 'Tuni', '2020-05-01', 'daughter');
    [, $husband] = PeopleFixtures::patient('Karim Uddin');
    PeopleFixtures::adult($own, $husband);
    [, $mother] = PeopleFixtures::patient('Amena Khatun');
    $second = PeopleFixtures::group($mother);
    PeopleFixtures::adult($second, $person);
    // A dependant who was removed is not part of the family any more.
    $gone = PeopleFixtures::dependant($own, 'Removed Child');
    DB::table('family_members')->where('person_id', $gone->id)->update(['left_at' => $this->clock->now()]);

    $props = accountLookupPage($this, accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc)));

    $families = collect($props['account']['families'])->keyBy('groupId');
    expect($families)->toHaveCount(2)
        ->and(array_keys($families[$own->id]))->toEqualCanonicalizing(['groupId', 'name', 'members'])
        ->and(collect($families[$own->id]['members'])->map(fn (array $m): array => [$m['name'], $m['role'], $m['relationship']])->sortBy(0)->values()->all())->toBe([
            ['Karim Uddin', 'adult', null],
            ['Rahima Begum', 'holder', null],
            ['Tuni', 'dependant', 'daughter'],
        ])
        ->and(array_keys($families[$own->id]['members'][0]))->toEqualCanonicalizing(['personId', 'name', 'role', 'relationship', 'joinedAt'])
        ->and($families[$own->id]['members'][0]['joinedAt'])->toBeString()
        ->and(collect($families[$second->id]['members'])->pluck('name')->sort()->values()->all())->toBe(['Amena Khatun', 'Rahima Begum'])
        // No birth date, no blood group and no write path: the page only tells operations what to guide.
        ->and(json_encode($props))->not->toContain('2020-05-01')
        ->and(json_encode($props))->not->toContain('Removed Child');
});

it('answers a number of a doctor, a partner, a staff account or nobody exactly like no match', function (): void {
    $staff = accountLookupStaff();
    $numbers = [
        'nobody' => FlowsFixtures::phone(),
        'doctor' => (string) User::factory()->kind('doctor')->withPhone()->create()->phone_enc,
        'partner' => (string) User::factory()->kind('partner')->withPhone()->create()->phone_enc,
        'staff' => (string) AccessFixtures::staff(['OPS'], 'Other Support')->phone_enc,
    ];

    $pages = [];
    foreach ($numbers as $kind => $phone) {
        $search = accountLookupSearch($this, $phone);
        $path = accountLookupPath($search);
        expect($path)->toMatch('#\A/admin/accounts/lookups/[A-Za-z0-9]{40}\z#');
        $props = accountLookupPage($this, $path);
        expect($props['searched'])->toBeTrue()->and($props['account'])->toBeNull();
        $pages[$kind] = [$search->status(), array_keys($search->headers->all()), $props];
    }

    // One shape for all four: the same status and headers of the answer, the same page.
    expect($pages['doctor'])->toBe($pages['nobody'])
        ->and($pages['partner'])->toBe($pages['nobody'])
        ->and($pages['staff'])->toBe($pages['nobody']);

    // One audit row each, all alike: on the staff user who searched, "no match", nothing about who holds the number.
    $audit = AccessFixtures::audits(StaffLookups::SEARCHED_ACCOUNT);
    expect($audit)->toHaveCount(4);
    foreach ($audit as $row) {
        expect($row->subject_id)->toBe($staff->id)
            ->and(json_decode((string) $row->after, true))->toBe(['has_match' => false])
            ->and($row->reason)->toBe(ACCOUNT_LOOKUP_REASON);
    }
    expect(DB::table('access_logs')->count())->toBe(0)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(4);
});

it('finds the patient account of a number that also holds a doctor account', function (): void {
    accountLookupStaff();
    [$patient] = PeopleFixtures::patient('Rahima Begum');
    $phone = (string) $patient->phone_enc;
    $doctor = User::factory()->kind('doctor')->create();
    DB::table('users')->where('id', $doctor->id)->update([
        'phone_enc' => DB::table('users')->where('id', $patient->id)->value('phone_enc'),
        'phone_hash' => DB::raw("(SELECT phone_hash FROM users WHERE id = '{$patient->id}')"),
    ]);

    $props = accountLookupPage($this, accountLookupPath(accountLookupSearch($this, $phone)));

    expect($props['account']['userId'])->toBe($patient->id)
        ->and($props['account']['kind'])->toBe('patient');
});

it('accepts the number as people type it, and refuses a search without a real number or a reason of 10 to 300 characters', function (): void {
    $staff = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;

    // The local form of the same number finds the same account.
    $props = accountLookupPage($this, accountLookupPath(accountLookupSearch($this, substr($phone, 3))));
    expect($props['account']['userId'])->toBe($patient->id);
    $before = DB::table('audit_logs')->count();

    foreach ([
        ['phone', '12345', ACCOUNT_LOOKUP_REASON],
        ['phone', '', ACCOUNT_LOOKUP_REASON],
        ['phone', 'Rahima Begum', ACCOUNT_LOOKUP_REASON],
        ['reason', $phone, ''],
        ['reason', $phone, 'too short'],
        ['reason', $phone, str_repeat('a', 301)],
    ] as [$field, $typedPhone, $reason]) {
        $answer = $this->withHeaders(['Accept' => 'application/json'])->post('/admin/accounts/search', ['phone' => $typedPhone, 'reason' => $reason]);
        $this->flushHeaders();
        $answer->assertStatus(422);
        expect(array_keys($answer->json('errors')))->toBe([$field]);
    }

    expect(DB::table('audit_logs')->count())->toBe($before)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('never searches by GET', function (): void {
    accountLookupStaff();
    [$patient] = PeopleFixtures::patient();

    $this->get('/admin/accounts/search?phone='.urlencode((string) $patient->phone_enc).'&reason='.urlencode(ACCOUNT_LOOKUP_REASON))
        ->assertStatus(405);
    expect(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0);
});

it('leads back to the empty form, always alike, for an id that is unknown, past its time or of another session', function (): void {
    $staff = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;
    $path = accountLookupPath(accountLookupSearch($this, $phone));
    expect(accountLookupPage($this, $path)['account']['userId'])->toBe($patient->id);

    $back = function (TestResponse $answer): array {
        $answer->assertRedirect();

        return [$answer->status(), parse_url((string) $answer->headers->get('Location'), PHP_URL_PATH)];
    };

    $unknown = $back($this->get('/admin/accounts/lookups/'.str_repeat('a', 40)));
    expect($unknown[1])->toBe('/admin/accounts');

    // Past its time (sessions.step_up_minutes, 10): the session still holds it, the page does not open.
    $this->clock->advance('10 minutes');
    AccessFixtures::signIn($staff, stepUp: false);
    expect(array_keys((array) session(StaffLookups::SESSION)))->toBe([basename($path)])
        ->and($back($this->get($path)))->toBe($unknown)
        ->and($back($this->get($path.'/history')))->toBe($unknown);

    // Another session of the same login (a new sign-in elsewhere): the id means nothing there.
    $live = accountLookupPath(accountLookupSearch($this, $phone));
    $rows = DB::table('audit_logs')->count();
    $this->flushSession();
    AccessFixtures::signIn($staff, stepUp: false);
    expect($back($this->get($live)))->toBe($unknown)
        ->and($back($this->get($live.'/history')))->toBe($unknown)
        ->and(DB::table('audit_logs')->count())->toBe($rows)
        ->and(AccessFixtures::audits(StaffLookups::READ_HISTORY))->toBe([]);
});

it('stops the 31st look-up of an hour with 429 and Retry-After, and counts the account history on the same limit', function (): void {
    $staff = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;

    for ($i = 0; $i < 29; $i++) {
        $path = accountLookupPath(accountLookupSearch($this, $phone));
    }
    // The 30th look-up of the hour is a history page.
    $this->withHeaders(SettingsFixtures::inertia())->get($path.'/history')->assertOk();
    $this->flushHeaders();

    $search = $this->withHeaders(['Accept' => 'application/json'])->post('/admin/accounts/search', ['phone' => $phone, 'reason' => ACCOUNT_LOOKUP_REASON]);
    $history = $this->get($path.'/history');
    $this->flushHeaders();

    $search->assertStatus(429);
    $history->assertStatus(429);
    expect($search->headers->get('Retry-After'))->not->toBeNull()
        ->and((int) $search->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($search->json('code'))->toBe('too_many_attempts')
        // Nothing was written for the refused ones.
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(30)
        // The page of a look-up already made still opens: reading it again is no new look-up.
        ->and(accountLookupPage($this, $path)['account']['userId'])->toBe($patient->id);
});

it('tells every active admin when a staff user passes the daily count on this page', function (): void {
    app(SettingsService::class)->asSystem()->set('accounts.patient_lookup_daily_alert', 10, SettingScope::global(), 'Test');
    $admin = AccessFixtures::staff(['ADM'], 'Admin One');
    accountLookupStaff();
    [$patient] = PeopleFixtures::patient('Rahima Begum');

    for ($i = 0; $i < 10; $i++) {
        accountLookupSearch($this, (string) $patient->phone_enc)->assertStatus(303);
    }
    expect(AccessFixtures::notices($admin, 'accounts.patient_lookup_high'))->toBe(0);

    accountLookupSearch($this, FlowsFixtures::phone())->assertStatus(303);
    accountLookupSearch($this, (string) $patient->phone_enc)->assertStatus(303);

    $notice = Notification::query()->where('template_key', 'accounts.patient_lookup_high')->where('user_id', $admin->id)->sole();
    expect($notice->title.' '.$notice->body_enc)->toContain('Sadia Support')->toContain('11')
        ->and($notice->title.' '.$notice->body_enc)->not->toContain('Rahima');
});

it('opens the account history only from a live look-up, and logs, counts and labels it', function (): void {
    $staff = accountLookupStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    $path = accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc));
    $this->clock->advance('1 minute');

    $response = $this->withHeaders(SettingsFixtures::inertia())->get($path.'/history');
    $this->flushHeaders();

    $response->assertOk();
    expect($response->json('component'))->toBe('admin/history')
        ->and($response->json('props.subject'))->toBe(['type' => 'account', 'label' => 'Rahima Begum'])
        ->and($response->json('props.actions.back'))->toEndWith($path)
        // The trail of that account: the look-up itself stands in it, with its reason.
        ->and(collect($response->json('props.history.data'))->pluck('action')->all())->toContain(StaffLookups::SEARCHED_ACCOUNT);

    $read = AccessFixtures::audits(StaffLookups::READ_HISTORY);
    expect($read)->toHaveCount(1)
        ->and($read[0]->actor_user_id)->toBe($staff->id)
        ->and($read[0]->subject_id)->toBe($patient->id)
        ->and($read[0]->reason)->toBe(ACCOUNT_LOOKUP_REASON)
        ->and(DB::table('access_logs')->where('user_id', $staff->id)->where('person_id', $person->id)->where('basis', 'staff_permission')->count())->toBe(2)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(2);
});

it('has no history under a look-up that found nobody, and none under a user id', function (): void {
    $staff = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    $miss = accountLookupPath(accountLookupSearch($this, FlowsFixtures::phone()));

    $this->get($miss.'/history')->assertNotFound();
    $this->get("/admin/accounts/{$patient->id}/history")->assertNotFound();
    $this->get("/admin/accounts/lookups/{$patient->id}/history")->assertRedirect();

    expect(AccessFixtures::audits(StaffLookups::READ_HISTORY))->toBe([])
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('locks a patient account through LockAccount with the reason, and offers unlock to an admin only', function (): void {
    $ops = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;
    DeviceSession::factory()->create(['user_id' => $patient->id]);
    $path = accountLookupPath(accountLookupSearch($this, $phone));

    $lock = $this->withHeaders(SettingsFixtures::inertia('http://localhost'.$path))->post("/admin/accounts/{$patient->id}/lock", ['reason' => 'Reported a stolen phone']);
    $this->flushHeaders();

    // Back to the look-up page it was sent from.
    $lock->assertStatus(303);
    expect(parse_url((string) $lock->headers->get('Location'), PHP_URL_PATH))->toBe($path)
        ->and(User::query()->findOrFail($patient->id)->status)->toBe('locked')
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->whereNull('revoked_at')->count())->toBe(0);
    $audit = AccessFixtures::audits('account.locked');
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($ops->id)
        ->and($audit[0]->subject_id)->toBe($patient->id)
        ->and($audit[0]->reason)->toBe('Reported a stolen phone');

    // The page now offers neither: it is locked, and OPS may not unlock.
    $account = accountLookupPage($this, $path)['account'];
    expect($account['status'])->toBe('locked')
        ->and($account['actions']['lock'])->toBeNull()
        ->and($account['actions']['unlock'])->toBeNull();
    $this->post("/admin/accounts/{$patient->id}/unlock", ['reason' => 'The phone was found again'])->assertForbidden();
    expect(User::query()->findOrFail($patient->id)->status)->toBe('locked');

    // An admin sees the unlock button and may use it.
    $admin = accountLookupStaff('ADM', 'Admin One');
    $adminPath = accountLookupPath(accountLookupSearch($this, $phone));
    expect(accountLookupPage($this, $adminPath)['account']['actions']['unlock'])->toEndWith("/admin/accounts/{$patient->id}/unlock");
    $unlock = $this->withHeaders(SettingsFixtures::inertia('http://localhost'.$adminPath))->post("/admin/accounts/{$patient->id}/unlock", ['reason' => 'The phone was found again']);
    $this->flushHeaders();
    $unlock->assertStatus(303);
    $unlocked = AccessFixtures::audits('account.unlocked');
    expect(User::query()->findOrFail($patient->id)->status)->toBe('active')
        ->and($unlocked)->toHaveCount(1)
        ->and($unlocked[0]->actor_user_id)->toBe($admin->id)
        ->and($unlocked[0]->reason)->toBe('The phone was found again');
});

it('signs a patient out of every device with a reason', function (): void {
    $ops = accountLookupStaff();
    [$patient] = PeopleFixtures::patient();
    DeviceSession::factory()->count(3)->create(['user_id' => $patient->id]);
    $path = accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc));

    $answer = $this->withHeaders(SettingsFixtures::inertia('http://localhost'.$path))->post("/admin/accounts/{$patient->id}/sign-out-all", ['reason' => 'The patient lost the tablet']);
    $this->flushHeaders();

    $answer->assertStatus(303);
    $audit = AccessFixtures::audits('account.signed_out_all');
    expect(parse_url((string) $answer->headers->get('Location'), PHP_URL_PATH))->toBe($path)
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->where('revoked_by', $ops->id)->count())->toBe(3)
        ->and(User::query()->findOrFail($patient->id)->status)->toBe('active')
        ->and($audit)->toHaveCount(1)
        ->and($audit[0]->actor_user_id)->toBe($ops->id)
        ->and($audit[0]->subject_id)->toBe($patient->id)
        ->and($audit[0]->reason)->toBe('The patient lost the tablet')
        ->and(json_decode((string) $audit[0]->after, true))->toBe(['devices_signed_out_count' => 3]);
});

it('asks a reason for lock, unlock and sign-out, and writes nothing without one', function (): void {
    accountLookupStaff('ADM');
    [$patient] = PeopleFixtures::patient();
    DeviceSession::factory()->create(['user_id' => $patient->id]);

    foreach (['lock', 'unlock', 'sign-out-all'] as $action) {
        foreach ([[], ['reason' => ''], ['reason' => str_repeat('a', 501)]] as $body) {
            $this->postJson("/admin/accounts/{$patient->id}/{$action}", $body)->assertStatus(422)->assertJsonValidationErrors('reason');
        }
    }

    expect(User::query()->findOrFail($patient->id)->status)->toBe('active')
        ->and(DB::table('device_sessions')->where('user_id', $patient->id)->whereNull('revoked_at')->count())->toBe(1)
        ->and(DB::table('audit_logs')->whereIn('action', ['account.locked', 'account.unlocked', 'account.signed_out_all'])->count())->toBe(0);
});

it('answers 404 for lock, unlock and sign-out on a staff, doctor or partner account, and changes nothing', function (string $kind): void {
    accountLookupStaff('ADM');
    $target = $kind === 'staff' ? AccessFixtures::staff(['ADM'], 'Other Admin') : User::factory()->kind($kind)->withPhone()->create();
    $device = DeviceSession::factory()->create(['user_id' => $target->id]);
    DB::table('users')->where('id', $target->id)->update(['status' => 'active']);

    foreach (['lock', 'unlock', 'sign-out-all'] as $action) {
        $this->postJson("/admin/accounts/{$target->id}/{$action}", ['reason' => 'An insider tries the patient page'])->assertNotFound();
    }
    $this->postJson('/admin/accounts/not-a-uuid/lock', ['reason' => 'An insider tries the patient page'])->assertNotFound();

    expect(User::query()->findOrFail($target->id)->status)->toBe('active')
        ->and(DB::table('device_sessions')->where('id', $device->id)->whereNull('revoked_at')->exists())->toBeTrue()
        ->and(DB::table('audit_logs')->whereIn('action', ['account.locked', 'account.unlocked', 'account.signed_out_all'])->count())->toBe(0);
})->with(['staff', 'doctor', 'partner']);

it('starts no admin grant cooling when the only admin locks a patient here (Interfaces 10)', function (): void {
    $admin = accountLookupStaff('ADM', 'Only Admin');
    AccessFixtures::signIn($admin);
    $target = AccessFixtures::staff(['OPS'], 'Target Staff');
    [$patient] = PeopleFixtures::patient();

    $this->postJson("/admin/accounts/{$patient->id}/lock", ['reason' => 'Reported a stolen phone'])->assertStatus(303);
    expect(User::query()->findOrFail($patient->id)->status)->toBe('locked');

    $grant = $this->putJson("/admin/staff/{$target->id}/roles", [
        'roles' => ['OPS', 'ADM'], 'rolesVersion' => AccessFixtures::rolesVersion($target), 'reason' => 'Night shift lead',
    ]);

    expect($grant->status())->toBe(303)
        ->and(DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $target->id)
            ->where('roles.code', 'ADM')->whereNull('user_roles.revoked_at')->exists())->toBeTrue();
});

/* plan-WP-08 decisions 36 and 51 (CR-28): a switched-off account shows the last day on which the person may come back. */
it('shows until when a switched-off person may come back: the day of AD-23 and of the patient, on the last day and after it', function (): void {
    $staff = accountLookupStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    $request = DeletionFixtures::off($person, $patient);
    $seen = function () use ($staff, $patient, $request): array {
        AccessFixtures::signIn($staff, stepUp: false);
        $account = accountLookupPage($this, accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc)))['account'];
        $admin = $this->withHeaders(SettingsFixtures::inertia())->get("/admin/data-requests/{$request->id}")->assertOk()->json('props.request.switchedOff.eraseAfter');
        $this->flushHeaders();
        // The page of the patient at the sign-in gate reads it through this contract.
        $own = app(WayBack::class)->of($patient->id)?->eraseAfter;

        return [$account, array_map(fn (mixed $day): int => CarbonImmutable::parse($day)->getTimestamp(), [$account['switchedOffUntil'], $admin, $own])];
    };
    $last = CarbonImmutable::parse('2027-03-16T23:59:59+06:00')->getTimestamp();

    [$account, $days] = $seen();
    expect($account['status'])->toBe('closed')
        // The day in Dhaka, and all of that day still counts.
        ->and($account['switchedOffUntil'])->toBe('2027-03-16T23:59:59+06:00')
        ->and($account['openDataRequests'])->toBe(1)
        ->and($days)->toBe([$last, $last, $last]);

    $this->clock->advance('60 days'); // the last day, noon
    expect($seen()[1])->toBe([$last, $last, $last])->and($this->clock->now()->getTimestamp())->toBeLessThan($last);
    $this->clock->advance('12 hours'); // the day after: not erased yet, so the same day stands, now in the past
    expect($seen()[1])->toBe([$last, $last, $last])->and($this->clock->now()->getTimestamp())->toBeGreaterThan($last);

    $request->forceFill(['status' => 'cancelled'])->save();
    $patient->refresh()->forceFill(['status' => 'active', 'closed_at' => null])->save();
    AccessFixtures::signIn($staff, stepUp: false);
    expect(accountLookupPage($this, accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc)))['account']['switchedOffUntil'])->toBeNull();
});

it('names the day also while the account that waits is locked, and offers the lock for a stolen phone', function (): void {
    $staff = accountLookupStaff('ADM', 'Admin One');
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    DeletionFixtures::off($person, $patient);
    $account = fn (): array => accountLookupPage($this, accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc)))['account'];

    expect($account()['actions']['lock'])->toEndWith("/admin/accounts/{$patient->id}/lock")->and($account()['actions']['unlock'])->toBeNull();
    app(LockAccount::class)->handle($staff, $patient->id, 'Reported a stolen phone');

    $locked = $account();
    expect($locked['status'])->toBe('locked')
        ->and($locked['switchedOffUntil'])->toBe('2027-03-16T23:59:59+06:00')
        ->and($locked['actions']['lock'])->toBeNull()
        ->and($locked['actions']['unlock'])->not->toBeNull();
});

it('gives a look-up page nothing about a person the search did not ask for', function (): void {
    accountLookupStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    [$other] = PeopleFixtures::patient('Someone Else');
    DB::table('persons')->where('id', $person->id)->update(['blood_group' => 'AB-']);

    $props = accountLookupPage($this, accountLookupPath(accountLookupSearch($this, (string) $patient->phone_enc)));

    expect(json_encode($props))->not->toContain('Someone Else')
        ->and(json_encode($props))->not->toContain($other->id)
        ->and(json_encode($props))->not->toContain('AB-')
        ->and(Person::query()->count())->toBe(2);
});
