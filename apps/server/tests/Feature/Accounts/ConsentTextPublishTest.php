<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Jobs\ConsentVersionCheckJob;
use App\Modules\Accounts\Jobs\PublishConsentVersionJob;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Support\ConsentPages;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AccessFixtures;
use Tests\Support\AdminPagesContract;
use Tests\Support\PeopleFixtures;
use Tests\Support\SettingsFixtures;

/*
 * plan-WP-08 decision 26: three new consent documents seeded as reference data (idempotent, bn and en, version 1, the
 * draft mark), beside WP-07's two sign-up documents.
 *
 * Decision 25 (AD-36): a new version of a key is a pair of drafts, edited while draft and published together with a
 * reason and a fresh step-up, which retires the version before it. Only a new version of a sign-up text asks every
 * patient again (PublishConsentVersionJob after the commit; ConsentVersionCheckJob repairs a lost one every day).
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot(); // seeds ConsentDocumentSeeder
});

it('seeds family_membership, caregiver_link and dependant_permission, published, version 1, in Bangla and English', function (string $key): void {
    $rows = DB::table('consent_documents')->where('key', $key)->orderBy('locale')->get();

    expect($rows->pluck('locale')->all())->toBe(['bn', 'en']);
    foreach ($rows as $row) {
        expect($row->status)->toBe('published')
            ->and((int) $row->version)->toBe(1)
            ->and($row->audience)->toBe('patient')
            ->and($row->purposes)->toBe('{sharing}')
            ->and($row->signup_tick)->toBeNull()
            ->and($row->title)->not->toBe('')
            ->and(str_contains((string) $row->body, ConsentPages::DRAFT_MARK))->toBeTrue();
    }
})->with(['family_membership', 'caregiver_link', 'dependant_permission']);

it('seeds again without a second row, and leaves the two sign-up documents as they were', function (): void {
    $before = DB::table('consent_documents')->orderBy('key')->orderBy('locale')->get(['id', 'key', 'locale'])->all();

    $this->seed(ConsentDocumentSeeder::class);

    expect(DB::table('consent_documents')->orderBy('key')->orderBy('locale')->get(['id', 'key', 'locale'])->all())->toEqual($before)
        ->and(DB::table('consent_documents')->whereNotNull('signup_tick')->distinct()->pluck('key')->sort()->values()->all())->toBe(['signup_optional', 'signup_required'])
        ->and(DB::table('consent_documents')->count())->toBe(10);
});

/** @return TestResponse<Response> a form of the admin pages as Inertia sends it, from $from */
function ctpSend(mixed $test, string $method, string $url, array $data, string $from = '/admin/consent-texts'): TestResponse
{
    $response = $test->withHeaders(SettingsFixtures::inertia('http://localhost'.$from))->{$method}($url, $data);
    $test->flushHeaders();

    return $response;
}

/** @return array<string, mixed> the own props of an admin page, checked against its type in types/admin-pages.d.ts */
function ctpPage(mixed $test, string $url, string $component): array
{
    $response = $test->withHeaders(SettingsFixtures::inertia())->get($url);
    $test->flushHeaders();
    $response->assertOk();
    expect($response->json('component'))->toBe($component);
    $own = array_filter((array) $response->json('props'), fn (string $key): bool => AdminPagesContract::declares($component, $key), ARRAY_FILTER_USE_KEY);
    expect(AdminPagesContract::mismatches($component, $own))->toBe([]);

    return $own;
}

/** @return array<string, mixed> */
function ctpDraftBody(string $key, array $purposes, array $change = []): array
{
    return [...['key' => $key, 'purposes' => $purposes, 'title' => 'New title', 'body' => "First part.\n\nSecond part.", 'reason' => 'The lawyer sent a new text'], ...$change];
}

/** Version 2 of $key as a pair of drafts, made through the page. @return array{bn: ConsentDocument, en: ConsentDocument} */
function ctpDrafts(mixed $test, string $key, array $purposes): array
{
    ctpSend($test, 'post', '/admin/consent-texts', ctpDraftBody($key, $purposes))->assertSessionHasNoErrors()->assertStatus(303);

    return ['bn' => ctpDocument($key, 2, 'bn'), 'en' => ctpDocument($key, 2, 'en')];
}

function ctpDocument(string $key, int $version, string $locale): ConsentDocument
{
    return ConsentDocument::query()->where(['key' => $key, 'version' => $version, 'locale' => $locale])->sole();
}

/** @return list<string> 'version locale status' of every row of the key */
function ctpStates(string $key): array
{
    return DB::table('consent_documents')->where('key', $key)->orderBy('version')->orderBy('locale')
        ->get()->map(fn (object $row): string => "{$row->version} {$row->locale} {$row->status}")->all();
}

const CTP_REQUIRED = ['terms', 'privacy', 'recording', 'ai_listening'];

it('has the five AD-36 routes, each signed in on the admin surface, behind the one key and the limiter; publishing asks a step-up', function (): void {
    $found = [];
    foreach (Route::getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'admin/consent-texts')) {
            $found[implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri()] = $route->gatherMiddleware();
        }
    }
    ksort($found);

    expect(array_keys($found))->toBe([
        'GET admin/consent-texts', 'GET admin/consent-texts/{key}/{version}', 'POST admin/consent-texts',
        'POST admin/consent-texts/{key}/{version}/publish', 'PUT admin/consent-texts/{doc}',
    ]);
    foreach ($found as $name => $middleware) {
        expect($middleware)->toContain('web', 'auth', 'device-session', 'surface:admin', 'idle', 'can:accounts.consent_texts.publish', 'throttle:api')
            ->and(in_array('step_up', $middleware, true))->toBe(str_ends_with($name, '/publish'));
    }
});

it('refuses a caller without the key on every route, and changes nothing', function (string $who): void {
    match ($who) {
        'operations' => AccessFixtures::actor(['OPS']),
        'a content editor' => AccessFixtures::actor(['CE']),
        'a patient' => PeopleFixtures::web(PeopleFixtures::patient()[0]),
        default => null,
    };
    $document = ctpDocument('signup_required', 1, 'en');
    $before = ctpStates('signup_required');

    $answers = [
        $this->get('/admin/consent-texts'),
        $this->get('/admin/consent-texts/signup_required/1'),
        $this->post('/admin/consent-texts', ctpDraftBody('signup_required', CTP_REQUIRED)),
        $this->put("/admin/consent-texts/{$document->id}", ['title' => 'x', 'body' => 'x', 'purposes' => CTP_REQUIRED, 'reason' => 'x']),
        $this->post('/admin/consent-texts/signup_required/1/publish', ['reason' => 'x']),
    ];

    foreach ($answers as $answer) {
        expect($answer->status())->toBeIn(in_array($who, ['operations', 'a content editor'], true) ? [403] : [302, 401, 403]);
        if ($answer->status() === 302) {
            expect((string) $answer->headers->get('Location'))->not->toContain('/admin/consent-texts');
        }
    }
    expect(ctpStates('signup_required'))->toBe($before);
})->with(['operations', 'a content editor', 'a patient', 'a guest']);

it('lists every key of every audience with its versions, newest first', function (): void {
    AccessFixtures::actor(['ADM']);
    ConsentDocument::factory()->published()->create(['key' => 'doctor_onboarding', 'audience' => 'doctor', 'signup_tick' => null, 'purposes' => ['recording'], 'version' => 1]);
    ctpDrafts($this, 'signup_required', CTP_REQUIRED);

    $props = ctpPage($this, '/admin/consent-texts', 'admin/consent-texts/index');
    $keys = array_column($props['keys'], null, 'key');

    expect(array_keys($keys))->toEqualCanonicalizing(['signup_required', 'signup_optional', 'family_membership', 'caregiver_link', 'dependant_permission', 'doctor_onboarding'])
        ->and($keys['doctor_onboarding']['audience'])->toBe('doctor')
        ->and($keys['signup_required'])->toMatchArray(['audience' => 'patient', 'signupTick' => 1, 'required' => true, 'purposes' => CTP_REQUIRED])
        ->and(array_map(fn (array $row): array => [$row['version'], $row['status']], $keys['signup_required']['versions']))->toBe([[2, 'draft'], [1, 'published']])
        ->and($keys['signup_required']['versions'][0]['publishedAt'])->toBeNull()
        ->and($keys['signup_required']['versions'][0]['url'])->toEndWith('/admin/consent-texts/signup_required/2')
        ->and($props['actions']['create'])->toEndWith('/admin/consent-texts');
});

it('makes a new version as a pair of drafts that keep what the key is for, and opens it', function (): void {
    $admin = AccessFixtures::actor(['ADM']);

    $response = ctpSend($this, 'post', '/admin/consent-texts', ctpDraftBody('signup_optional', ['offers', 'improvement', 'sharing']));

    expect($response->assertStatus(303)->headers->get('Location'))->toEndWith('/admin/consent-texts/signup_optional/2');
    foreach (['bn', 'en'] as $locale) {
        $draft = ctpDocument('signup_optional', 2, $locale);
        expect([$draft->status, $draft->audience, $draft->signup_tick, $draft->is_required, $draft->title, $draft->body, $draft->published_at])
            ->toBe(['draft', 'patient', 2, false, 'New title', "First part.\n\nSecond part.", null])
            ->and($draft->purposes)->toEqualCanonicalizing(['improvement', 'offers', 'sharing']);
    }
    $audits = AccessFixtures::audits('consent_text.drafted');
    expect($audits)->toHaveCount(1)
        ->and($audits[0]->reason)->toBe('The lawyer sent a new text')
        ->and($audits[0]->actor_user_id)->toBe($admin->id)
        ->and($audits[0]->before.$audits[0]->after.$audits[0]->reason)->not->toContain('First part');
});

it('refuses a draft that is not one', function (array $change, string $field): void {
    AccessFixtures::actor(['ADM']);
    $before = DB::table('consent_documents')->count();

    ctpSend($this, 'post', '/admin/consent-texts', ctpDraftBody('signup_required', CTP_REQUIRED, $change))->assertSessionHasErrors($field);

    expect(DB::table('consent_documents')->count())->toBe($before);
})->with([
    'a key nobody has' => [['key' => 'made_up'], 'key'],
    'no title' => [['title' => ' '], 'title'],
    'a title of 201' => [['title' => str_repeat('a', 201)], 'title'],
    'no text' => [['body' => ''], 'body'],
    'a text of 50,001' => [['body' => str_repeat('a', 50001)], 'body'],
    'no reason' => [['reason' => ''], 'reason'],
    'an unknown purpose' => [['purposes' => [...CTP_REQUIRED, 'selling']], 'purposes.4'],
    'a purpose dropped' => [['purposes' => ['terms', 'privacy', 'recording']], 'purposes'],
]);

it('keeps one draft version open for a key: a second one is refused', function (): void {
    AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'signup_required', CTP_REQUIRED);

    ctpSend($this, 'post', '/admin/consent-texts', ctpDraftBody('signup_required', CTP_REQUIRED))->assertSessionHasErrors('key');

    expect(ctpStates('signup_required'))->toBe(['1 bn published', '1 en published', '2 bn draft', '2 en draft']);
});

it('edits one language of a draft; the purposes belong to the version, so both languages take them', function (): void {
    AccessFixtures::actor(['ADM']);
    $drafts = ctpDrafts($this, 'caregiver_link', ['sharing']);
    $page = ctpPage($this, '/admin/consent-texts/caregiver_link/2', 'admin/consent-texts/edit');
    expect($page['lockedPurposes'])->toBe(['sharing'])
        ->and($page['texts']['en']['documentId'])->toBe($drafts['en']->id)
        ->and($page['actions']['publish'])->toEndWith('/admin/consent-texts/caregiver_link/2/publish');

    ctpSend($this, 'put', (string) parse_url($page['texts']['en']['updateUrl'], PHP_URL_PATH),
        ['title' => 'English title', 'body' => 'English text', 'purposes' => ['consult', 'sharing'], 'reason' => 'Clearer words'], '/admin/consent-texts/caregiver_link/2')
        ->assertSessionHasNoErrors()->assertStatus(303);

    $en = $drafts['en']->refresh();
    $bn = $drafts['bn']->refresh();
    expect([$en->title, $en->body])->toBe(['English title', 'English text'])
        ->and($en->purposes)->toEqualCanonicalizing(['consult', 'sharing'])
        ->and([$bn->title, $bn->body])->toBe(['New title', "First part.\n\nSecond part."])
        ->and($bn->purposes)->toEqualCanonicalizing(['consult', 'sharing'])
        ->and(AccessFixtures::audits('consent_text.updated'))->toHaveCount(1)
        ->and(AccessFixtures::audits('consent_text.updated')[0]->reason)->toBe('Clearer words');

    // A purpose this draft gained may go again; one the version before it holds never does.
    $put = fn (array $purposes): TestResponse => ctpSend($this, 'put', "/admin/consent-texts/{$en->id}", ['title' => 'English title', 'body' => 'English text', 'purposes' => $purposes, 'reason' => 'Purposes']);
    $put(['consult'])->assertSessionHasErrors('purposes');
    $put(['sharing'])->assertSessionHasNoErrors();
    expect($bn->refresh()->purposes)->toBe(['sharing']);
});

it('refuses an edit of a published or a retired text, on the page and in the database', function (): void {
    AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'caregiver_link', ['sharing']);
    ctpSend($this, 'post', '/admin/consent-texts/caregiver_link/2/publish', ['reason' => 'Signed off'])->assertSessionHasNoErrors();

    foreach ([1 => 'retired', 2 => 'published'] as $version => $status) {
        $document = ctpDocument('caregiver_link', $version, 'en');
        $title = $document->title;
        $page = ctpPage($this, "/admin/consent-texts/caregiver_link/{$version}", 'admin/consent-texts/edit');
        expect($page['status'])->toBe($status)
            ->and([$page['texts']['en']['updateUrl'], $page['texts']['bn']['updateUrl'], $page['actions']['publish']])->toBe([null, null, null]);

        ctpSend($this, 'put', "/admin/consent-texts/{$document->id}", ['title' => 'Changed', 'body' => 'Changed', 'purposes' => ['sharing'], 'reason' => 'x'])->assertSessionHasErrors('form');
        expect($document->refresh()->title)->toBe($title);

        DB::statement('SAVEPOINT ctp_refused');
        expect(fn () => DB::table('consent_documents')->where('id', $document->id)->update(['title' => 'Changed']))->toThrow(QueryException::class);
        DB::statement('ROLLBACK TO SAVEPOINT ctp_refused');
    }
});

it('publishes both languages and retires the version before it, with the reason and who did it', function (): void {
    Queue::fake();
    $admin = AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'signup_required', CTP_REQUIRED);

    ctpSend($this, 'post', '/admin/consent-texts/signup_required/2/publish', ['reason' => 'The lawyer signed it off'], '/admin/consent-texts/signup_required/2')
        ->assertSessionHasNoErrors()->assertStatus(303);

    $published = ctpDocument('signup_required', 2, 'bn');
    $audits = AccessFixtures::audits('consent_text.published');
    expect(ctpStates('signup_required'))->toBe(['1 bn retired', '1 en retired', '2 bn published', '2 en published'])
        ->and($published->published_by)->toBe($admin->id)
        ->and($published->published_at?->equalTo($this->clock->now()))->toBeTrue()
        ->and($audits)->toHaveCount(1)
        ->and($audits[0]->reason)->toBe('The lawyer signed it off')
        ->and(ctpStates('signup_optional'))->toBe(['1 bn published', '1 en published']);
    Queue::assertPushed(PublishConsentVersionJob::class, 1);

    // Sent again (a double click): refused, and nothing is told to anybody a second time.
    ctpSend($this, 'post', '/admin/consent-texts/signup_required/2/publish', ['reason' => 'Again'])->assertSessionHasErrors('form');
    Queue::assertPushed(PublishConsentVersionJob::class, 1);
    expect(AccessFixtures::audits('consent_text.published'))->toHaveCount(1);
});

it('does not publish without a fresh step-up, a reason, or both languages written', function (): void {
    $admin = AccessFixtures::actor(['ADM'], stepUp: false);
    $drafts = ctpDrafts($this, 'signup_required', CTP_REQUIRED);
    $url = '/admin/consent-texts/signup_required/2/publish';
    $before = ctpStates('signup_required');

    ctpSend($this, 'post', $url, ['reason' => 'Signed off']);
    expect(ctpStates('signup_required'))->toBe($before);

    AccessFixtures::signIn($admin);
    ctpSend($this, 'post', $url, ['reason' => ' '])->assertSessionHasErrors('reason');
    expect(ctpStates('signup_required'))->toBe($before);

    // A language left empty (only a hand in the database can do it) or missing: no publish button, and no publish.
    DB::table('consent_documents')->where('id', $drafts['bn']->id)->update(['body' => '  ']);
    expect(ctpPage($this, '/admin/consent-texts/signup_required/2', 'admin/consent-texts/edit')['actions']['publish'])->toBeNull();
    ctpSend($this, 'post', $url, ['reason' => 'Signed off'])->assertSessionHasErrors('form');
    expect(ctpStates('signup_required'))->toBe($before);
    $this->get('/admin/consent-texts/signup_required/9')->assertNotFound();
    ctpSend($this, 'post', '/admin/consent-texts/signup_required/9/publish', ['reason' => 'x'])->assertNotFound();
});

it('asks every patient again after a new sign-up text, and nobody after another text (FR-ACC-08)', function (string $key, array $purposes, bool $asked): void {
    [$patient] = PeopleFixtures::patient();
    $staff = AccessFixtures::actor(['ADM']);
    ctpDrafts($this, $key, $purposes);
    expect($patient->refresh()->consent_check_due)->toBeFalse();

    ctpSend($this, 'post', "/admin/consent-texts/{$key}/2/publish", ['reason' => 'Signed off'])->assertSessionHasNoErrors();

    expect($patient->refresh()->consent_check_due)->toBe($asked)
        ->and($staff->refresh()->consent_check_due)->toBeFalse();
})->with([
    'the required text' => ['signup_required', CTP_REQUIRED, true],
    'the optional text' => ['signup_optional', ['improvement', 'offers'], true],
    'the caregiver text' => ['caregiver_link', ['sharing'], false],
    'the family text' => ['family_membership', ['sharing'], false],
    'the declaration' => ['dependant_permission', ['sharing'], false],
]);

it('asks no patient again after a new text for doctors', function (): void {
    [$patient] = PeopleFixtures::patient();
    foreach (['bn', 'en'] as $locale) {
        ConsentDocument::factory()->published()->create(['key' => 'doctor_onboarding', 'audience' => 'doctor', 'signup_tick' => null, 'purposes' => ['recording'], 'version' => 1, 'locale' => $locale]);
    }
    AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'doctor_onboarding', ['recording']);

    ctpSend($this, 'post', '/admin/consent-texts/doctor_onboarding/2/publish', ['reason' => 'Signed off'])->assertSessionHasNoErrors();

    expect(ctpStates('doctor_onboarding'))->toBe(['1 bn retired', '1 en retired', '2 bn published', '2 en published'])
        ->and($patient->refresh()->consent_check_due)->toBeFalse()
        ->and(app(ConsentStatus::class)->isCurrent($patient))->toBeTrue();
});

it('flags the patients the same way when the job runs twice', function (): void {
    [$one] = PeopleFixtures::patient();
    [$two] = PeopleFixtures::patient();
    $staff = AccessFixtures::staff(['OPS']);

    foreach ([1, 2] as $run) {
        app()->call([new PublishConsentVersionJob('signup_required'), 'handle']);
        expect(User::query()->where('consent_check_due', true)->pluck('id')->all())->toEqualCanonicalizing([$one->id, $two->id])
            ->and($staff->refresh()->consent_check_due)->toBeFalse();
    }
});

it('repairs a lost dispatch every day: the same people are asked again, and only them', function (): void {
    Queue::fake(); // the job is dropped on the way
    [$patient] = PeopleFixtures::patient();
    [$accepted] = PeopleFixtures::patient();
    [$locked] = PeopleFixtures::patient();
    DB::table('users')->where('id', $locked->id)->update(['status' => 'locked']);
    $staff = AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'signup_required', CTP_REQUIRED);
    ctpSend($this, 'post', '/admin/consent-texts/signup_required/2/publish', ['reason' => 'Signed off'])->assertSessionHasNoErrors();
    DB::table('consent_records')->insert([
        'person_id' => DB::table('persons')->where('user_id', $accepted->id)->value('id'), 'given_by_user_id' => $accepted->id, 'method' => 'in_app_tick',
        'consent_document_id' => ctpDocument('signup_required', 2, 'bn')->id, 'action' => 'given', 'context' => 'reconsent', 'recorded_at' => $this->clock->now()->addMinute()->format('Y-m-d H:i:s.uP'),
    ]);
    expect($patient->refresh()->consent_check_due)->toBeFalse();

    foreach ([1, 2] as $run) {
        app()->call([new ConsentVersionCheckJob, 'handle']);
        expect($patient->refresh()->consent_check_due)->toBeTrue()
            ->and($accepted->refresh()->consent_check_due)->toBeFalse()
            ->and($locked->refresh()->consent_check_due)->toBeFalse()
            ->and($staff->refresh()->consent_check_due)->toBeFalse();
    }
});

it('finds nobody to ask again when a new OPTIONAL text was published, or while no required text is', function (): void {
    [$patient] = PeopleFixtures::patient();
    Queue::fake();
    AccessFixtures::actor(['ADM']);
    ctpDrafts($this, 'signup_optional', ['improvement', 'offers']);
    ctpSend($this, 'post', '/admin/consent-texts/signup_optional/2/publish', ['reason' => 'Signed off'])->assertSessionHasNoErrors();
    app()->call([new ConsentVersionCheckJob, 'handle']);
    expect($patient->refresh()->consent_check_due)->toBeFalse();

    // Nothing to accept: asking would lock everyone out with an empty page.
    DB::table('consent_documents')->where('key', 'signup_required')->update(['status' => 'retired']);
    app()->call([new ConsentVersionCheckJob, 'handle']);
    expect($patient->refresh()->consent_check_due)->toBeFalse();
});

it('runs the daily check from the schedule', function (): void {
    $names = array_map(fn ($event): string => (string) $event->description, Schedule::events());

    expect(array_values(array_filter($names, fn (string $name): bool => str_contains($name, 'ConsentVersionCheckJob'))))->toHaveCount(1);
});

it('never lets a patient read a draft', function (): void {
    AccessFixtures::actor(['ADM']);
    $drafts = ctpDrafts($this, 'signup_required', CTP_REQUIRED);
    [$patient] = PeopleFixtures::patient();

    PeopleFixtures::web($patient);
    $this->getJson("/app/consent-texts/{$drafts['bn']->id}")->assertNotFound();
    $this->getJson('/app/consent-texts/'.ctpDocument('signup_required', 1, 'bn')->id)->assertOk();
    expect(app(ConsentStatus::class)->current('bn')['signup_required']->version)->toBe(1);
});
