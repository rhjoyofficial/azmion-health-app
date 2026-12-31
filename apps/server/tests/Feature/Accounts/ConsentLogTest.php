<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\RecordConsent;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Support\StaffLookups;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\ConsentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-08 decision 28: AD-57, the consent log. An admin reads any person's consent history; operations only with a
 * written reason, and until it is given the page shows neither the person nor a row (review RW8S3, L2). The search is a
 * POST with an exact phone (patient accounts only) or a person id; it is logged, counted with AD-09 and leads (303) to
 * GET /admin/consent-log/searches/{search}, whose address holds no phone and no reason. It has a key of its own: whoever
 * may read only their OWN history (another key) is refused here and has no menu item for it.
 */

const CONSENT_LOG_REASON = 'The patient asked what they agreed to';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

function consentLogStaff(string $role = 'OPS'): User
{
    $staff = AccessFixtures::staff([$role], 'Sadia Support');
    AccessFixtures::signIn($staff, stepUp: false);

    return $staff;
}

/** @return TestResponse<Response> the search as the page posts it */
function consentLogSearch(mixed $test, array $data): TestResponse
{
    $response = $test->withHeaders(SettingsFixtures::inertia('http://localhost/admin/consent-log'))->post('/admin/consent-log/search', $data);
    $test->flushHeaders();

    return $response;
}

function consentLogPath(TestResponse $search): string
{
    $location = (string) $search->assertStatus(303)->headers->get('Location');
    expect(parse_url($location, PHP_URL_QUERY))->toBeNull();

    return (string) parse_url($location, PHP_URL_PATH);
}

/** @return array<string, mixed> the page's own props, checked against ConsentLogPageProps */
function consentLogPage(mixed $test, string $url): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $test->flushHeaders();
    $response->assertOk();
    expect($response->json('component'))->toBe('admin/consent-log');
    $own = array_filter((array) $response->json('props'), fn (string $key): bool => AdminPagesContract::declares('admin/consent-log', $key), ARRAY_FILTER_USE_KEY);
    expect(AdminPagesContract::mismatches('admin/consent-log', $own))->toBe([]);

    return $own;
}

it('has the three AD-57 routes, each signed in on the admin surface, behind the key and its limiter', function (): void {
    $found = [];
    foreach (Route::getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'admin/consent-log')) {
            $found[implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route->gatherMiddleware();
        }
    }
    ksort($found);

    expect(array_keys($found))->toBe(['GET admin/consent-log', 'GET admin/consent-log/searches/{search}', 'POST admin/consent-log/search']);
    foreach ($found as $name => $middleware) {
        expect($middleware)->toContain('web', 'auth', 'device-session', 'surface:admin', 'idle', 'can:accounts.consent_log.read',
            str_starts_with($name, 'POST') ? 'throttle:patient_lookup' : 'throttle:api');
    }
});

it('refuses whoever may read only their own history, and whoever has no key, on every route', function (string $who): void {
    [$patient, $person] = PeopleFixtures::patient();
    $phone = (string) $patient->phone_enc;
    match ($who) {
        'a health worker' => consentLogStaff('HW'),
        'a finance officer' => consentLogStaff('FIN'),
        'a medical lead' => consentLogStaff('ML'),
        'a patient' => PeopleFixtures::web($patient),
        default => null,
    };

    $answers = [
        $this->get('/admin/consent-log'),
        $this->post('/admin/consent-log/search', ['phone' => $phone, 'reason' => CONSENT_LOG_REASON]),
        $this->post('/admin/consent-log/search', ['person_id' => $person->id, 'reason' => CONSENT_LOG_REASON]),
        $this->post('/admin/consent-log/search', []),
        $this->get('/admin/consent-log/searches/'.str_repeat('a', 40)),
    ];

    foreach ($answers as $answer) {
        expect($answer->status())->toBeIn(in_array($who, ['a patient', 'a guest'], true) ? [302, 401, 403] : [403]);
        if ($answer->status() === 302) {
            expect((string) $answer->headers->get('Location'))->not->toContain('/admin/consent-log');
        }
    }
    expect(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0)
        ->and(DB::table('access_logs')->count())->toBe(0);
})->with(['a health worker', 'a finance officer', 'a medical lead', 'a patient', 'a guest']);

it('shows nobody and no row before a search, and says who must write a reason', function (string $role, bool $needsReason): void {
    consentLogStaff($role);

    $props = consentLogPage($this, '/admin/consent-log');

    expect([$props['needsReason'], $props['person'], $props['records'], $props['filters']['personId']])->toBe([$needsReason, null, null, null])
        ->and($props['actions']['search'])->toEndWith('/admin/consent-log/search')
        // The key filter matches a whole key, so the page offers the keys there are and nobody types one.
        ->and($props['textKeys'] ?? 'no list')->toBe(['caregiver_link', 'consult_consent', 'dependant_permission', 'family_membership', 'invitee_call', 'pharmacy_send', 'referral_share', 'signup_optional', 'signup_required']);
})->with([['OPS', true], ['ADM', false]]);

it('gives operations no person and no row without a written reason, and writes nothing', function (?string $reason): void {
    consentLogStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');

    foreach ([['phone' => (string) $patient->phone_enc], ['person_id' => $person->id]] as $who) {
        consentLogSearch($this, [...$who, 'reason' => $reason])->assertSessionHasErrors('reason');
    }

    expect(json_encode(consentLogPage($this, '/admin/consent-log')))->not->toContain('Rahima')
        ->and(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0);
})->with(['none' => [null], 'too short' => ['too short'], 'too long' => [str_repeat('a', 301)]]);

it('shows the history newest first after a reasoned search by phone, logged and counted, with no phone or reason in the address', function (): void {
    $staff = consentLogStaff();
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    $this->clock->advance('10 minutes');
    ConsentRecord::factory()->create(['person_id' => $person->id, 'given_by_user_id' => $patient->id, 'consent_document_id' => ConsentFixtures::document('signup_required')->id,
        'action' => 'withdrawn', 'purpose' => 'ai_listening', 'context' => 'settings', 'recorded_at' => $this->clock->now()]);

    $path = consentLogPath(consentLogSearch($this, ['phone' => (string) $patient->phone_enc, 'reason' => CONSENT_LOG_REASON]));
    expect($path)->toMatch('#\A/admin/consent-log/searches/[A-Za-z0-9]{40}\z#');
    $props = consentLogPage($this, $path);

    expect($props['person'])->toBe(['personId' => $person->id, 'name' => 'Rahima Begum'])
        ->and($props['records']['data'][0])->toMatchArray(['documentKey' => 'signup_required', 'version' => 1, 'locale' => 'bn', 'purpose' => 'ai_listening',
            'action' => 'withdrawn', 'context' => 'settings', 'givenByName' => 'Rahima Begum', 'recordedAt' => '2027-01-15T12:10:00+06:00'])
        ->and($props['records']['meta']['total'])->toBe(ConsentFixtures::rows($person->id)->count())
        ->and(json_encode($props))->not->toContain(substr((string) $patient->phone_enc, -8))
        ->and(json_encode($props))->not->toContain(CONSENT_LOG_REASON);

    $audits = AccessFixtures::audits(StaffLookups::SEARCHED_CONSENT_LOG);
    expect($audits)->toHaveCount(1)
        ->and([$audits[0]->actor_user_id, $audits[0]->reason])->toBe([$staff->id, CONSENT_LOG_REASON])
        ->and(DB::table('access_logs')->where('person_id', $person->id)->where('user_id', $staff->id)->where('basis', 'staff_permission')->count())->toBe(1)
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1);
});

it('lets an admin search without a reason, logged and counted all the same, also for a person without a phone', function (): void {
    $admin = consentLogStaff('ADM');
    [$holder, $own] = PeopleFixtures::patient('Karim Uddin');
    $child = PeopleFixtures::dependant(PeopleFixtures::group($own), 'Tuni');
    ConsentFixtures::actor($holder);
    app(RecordConsent::class)->handle($child->id, ConsentFixtures::document('signup_required'), 'given', 'in_app_tick', 'dependant', $holder);
    AccessFixtures::signIn($admin, stepUp: false);

    $props = consentLogPage($this, consentLogPath(consentLogSearch($this, ['person_id' => strtoupper($child->id)])));

    expect($props['person'])->toBe(['personId' => $child->id, 'name' => 'Tuni'])
        ->and($props['records']['data'][0]['givenByName'])->toBe('Karim Uddin')
        ->and(AccessFixtures::audits(StaffLookups::SEARCHED_CONSENT_LOG))->toHaveCount(1)
        ->and(app(StaffLookups::class)->countToday($admin->id))->toBe(1)
        ->and(DB::table('access_logs')->where('person_id', $child->id)->where('user_id', $admin->id)->count())->toBe(1);
});

it('answers a number of a doctor, of staff or of nobody, and an unknown person id, with the one no-match sentence', function (string $who): void {
    $staff = consentLogStaff();
    $data = match ($who) {
        'a doctor' => ['phone' => (string) User::factory()->kind('doctor')->withPhone()->create()->phone_enc],
        'staff' => ['phone' => (string) AccessFixtures::staff(['OPS'], 'Other Support')->phone_enc],
        'nobody' => ['phone' => FlowsFixtures::phone()],
        default => ['person_id' => '01900000-0000-7000-8000-000000000000'],
    };

    $search = consentLogSearch($this, [...$data, 'reason' => CONSENT_LOG_REASON]);

    // The search takes a number or a person id, so the sentence speaks of both (review of group C, L6).
    $search->assertSessionHasErrors(['search' => Words::get('accounts.consent_log.no_match')]);
    expect(Words::get('accounts.consent_log.no_match'))->not->toBe('accounts.consent_log.no_match')->not->toBe(Words::get('accounts.admin.no_match'));
    $props = consentLogPage($this, consentLogPath($search));
    expect([$props['person'], $props['records'], $props['filters']['personId']])->toBe([null, null, null])
        ->and(app(StaffLookups::class)->countToday($staff->id))->toBe(1)
        ->and(json_decode((string) AccessFixtures::audits(StaffLookups::SEARCHED_CONSENT_LOG)[0]->after, true))->toBe(['has_match' => false])
        ->and(DB::table('access_logs')->count())->toBe(0);
})->with(['a doctor', 'staff', 'nobody', 'an unknown id']);

it('takes exactly one of a phone and a person id, each a real one', function (array $data, string $field): void {
    consentLogStaff('ADM');

    consentLogSearch($this, $data)->assertSessionHasErrors($field);
    expect(DB::table('audit_logs')->whereIn('action', StaffLookups::COUNTED)->count())->toBe(0);
})->with([
    'nothing' => [[], 'phone'],
    'both' => [['phone' => '01712345678', 'person_id' => '01900000-0000-7000-8000-000000000000'], 'phone'],
    'half a number' => [['phone' => '01712'], 'phone'],
    'a name' => [['phone' => 'Rahima'], 'phone'],
    'no uuid' => [['person_id' => '123'], 'person_id'],
]);

it('filters by key and by Dhaka day and pages, and never gives a row of another person', function (): void {
    consentLogStaff('ADM');
    [$patient, $person] = PeopleFixtures::patient('Rahima Begum');
    [$other] = PeopleFixtures::patient('Somebody Else');
    // 23:59 on the 20th and 00:01 on the 21st, Dhaka time.
    foreach (['2027-01-20 17:59:00+00', '2027-01-20 18:01:00+00'] as $at) {
        ConsentRecord::factory()->create(['person_id' => $person->id, 'given_by_user_id' => $patient->id, 'consent_document_id' => ConsentFixtures::document('signup_optional')->id,
            'context' => 'settings', 'recorded_at' => $at]);
    }
    $path = consentLogPath(consentLogSearch($this, ['person_id' => $person->id]));
    $count = fn (string $query): int => consentLogPage($this, "{$path}?{$query}")['records']['meta']['total'];
    $all = ConsentFixtures::rows($person->id);

    expect($count('filter[key]=signup_required'))->toBe($all->where('key', 'signup_required')->count())
        ->and($count('filter[from]=2027-01-20&filter[to]=2027-01-20'))->toBe(1)
        ->and($count('filter[from]=2027-01-21'))->toBe(1)
        ->and($count('filter[to]=2027-01-19'))->toBe($all->count() - 2)
        ->and(consentLogPage($this, "{$path}?limit=1&page=2")['records']['data'])->toHaveCount(1)
        ->and(consentLogPage($this, "{$path}?filter[key]=signup_optional&filter[from]=2027-01-20")['filters'])
        ->toBe(['personId' => $person->id, 'key' => 'signup_optional', 'from' => '2027-01-20', 'to' => null])
        ->and(json_encode(consentLogPage($this, $path)))->not->toContain('Somebody Else');
    $this->withHeaders(['Accept' => 'application/json'])->get("{$path}?filter[from]=yesterday")->assertStatus(422);
});

it('leads back to the empty form from a search that is past its time, unknown, of AD-09, of another session, or opened without a reason by somebody who needs one', function (): void {
    $admin = consentLogStaff('ADM');
    [, $person] = PeopleFixtures::patient();
    $path = consentLogPath(consentLogSearch($this, ['person_id' => $person->id]));
    $form = fn (string $url) => $this->get($url)->assertStatus(303)->assertRedirect('/admin/consent-log');

    $form('/admin/consent-log/searches/'.str_repeat('a', 40));
    $form('/admin/consent-log/searches/nothing');

    // The same login loses the admin role: from now on a reason is needed, and this search has none.
    DB::table('user_roles')->where('user_id', $admin->id)->update(['role_id' => AccessFixtures::role('OPS')->id]);
    app()->forgetScopedInstances();
    $form($path);
    DB::table('user_roles')->where('user_id', $admin->id)->update(['role_id' => AccessFixtures::role('ADM')->id]);
    app()->forgetScopedInstances();
    consentLogPage($this, $path);

    // A search lives as long as a step-up (sessions.step_up_minutes, 10).
    $this->clock->advance('11 minutes');
    $form($path);
});

it('asks as many queries for a page of twenty rows as for one', function (): void {
    consentLogStaff('ADM');
    [, $person] = PeopleFixtures::patient();
    $path = consentLogPath(consentLogSearch($this, ['person_id' => $person->id]));
    $add = function (int ...$numbers) use ($person): void {
        foreach ($numbers as $n) {
            ConsentRecord::factory()->create(['person_id' => $person->id, 'given_by_user_id' => PeopleFixtures::patient("Giver {$n}")[0]->id,
                'consent_document_id' => ConsentFixtures::document('caregiver_link')->id, 'context' => 'settings', 'recorded_at' => $this->clock->now()]);
        }
    };
    $count = function () use ($path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        consentLogPage($this, $path);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // New accounts before both counts: making one empties the cache of the permissions.
    $add(1);
    $few = $count();
    $add(...range(2, 16));

    expect($count())->toBe($few);
});
