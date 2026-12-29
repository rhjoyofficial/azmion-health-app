<?php

declare(strict_types=1);

use App\Core\Ui\BrandTheme;
use App\Core\Ui\SharedUiProps;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 * The error page when nothing behind the app answers (WALK-W12A-3, finding 4). With the database down and somebody signed in the page
 * asked for the language of that person, that asked the database, and the answer had 0 bytes: an empty white box. So the page is made
 * from the request alone when the usual one cannot be made, and when that fails too, one plain page in both languages comes.
 */

const ALONE_SECRET = 'boom-in-the-server';

const ALONE_SURFACES = ['patient' => '/app', 'console' => '/console', 'admin' => '/admin'];

beforeEach(function (): void {
    $this->withoutVite();
    config(['app.debug' => false]);
    $this->database = config('database.default');
    foreach (ALONE_SURFACES as $surface => $path) {
        Route::middleware('web')->get("{$path}/_alone", fn () => DB::table('users')->count())->defaults('surface', $surface);
        Route::middleware('web')->get("{$path}/_alone/broken", fn () => throw new RuntimeException(ALONE_SECRET))->defaults('surface', $surface);
        Route::middleware('web')->post("{$path}/_alone/form", fn () => throw new RuntimeException(ALONE_SECRET))->defaults('surface', $surface);
    }
    app('router')->getRoutes()->refreshNameLookups();
});

// RefreshDatabase ends its transaction on the usual connection.
afterEach(fn () => config(['database.default' => $this->database]));

/** From now on the database refuses every connection. */
function aloneDatabaseGone(): void
{
    config([
        'database.connections.gone' => [...config('database.connections.pgsql'), 'url' => null, 'host' => '127.0.0.1', 'port' => 1],
        'database.default' => 'gone',
    ]);
}

/** From now on the sessions and the cache live in a valkey that is not there. */
function aloneValkeyGone(): void
{
    foreach (['default', 'cache'] as $connection) {
        config(["database.redis.{$connection}" => ['url' => null, 'host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'max_retries' => 0]]);
    }
    config(['session.driver' => 'redis', 'cache.default' => 'redis']);
    foreach (['redis', 'cache', 'session', 'session.store'] as $service) {
        app()->forgetInstance($service);
    }
    Redis::clearResolvedInstances();
    Cache::clearResolvedInstances();
}

/** Signed in as a browser is: the session names the person, and only the database knows them. */
function aloneSignIn(): void
{
    test()->withSession([Auth::guard('web')->getName() => '0198c0de-0000-7000-8000-000000000001']);
}

function aloneVisit(string $path, bool $isVisit): TestResponse
{
    return test()->withHeaders($isVisit ? [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ] : [])->get($path);
}

/** @return array<string, mixed> the page of Inertia in the answer */
function alonePage(TestResponse $answer, bool $isVisit): array
{
    return $isVisit ? $answer->json() : $answer->viewData('page');
}

function aloneExpectNoCause(TestResponse $answer): void
{
    foreach (['SQLSTATE', '127.0.0.1', 'refused', 'Redis', ALONE_SECRET, 'Exception'] as $word) {
        $answer->assertDontSee($word, false);
    }
}

dataset('surfaces', [
    'patient' => ['patient', 'bn'],
    'console' => ['console', 'en'],
    'admin' => ['admin', 'en'],
]);
dataset('ways', ['a full load' => [false], 'a visit of Inertia' => [true]]);

it('comes without the database, for somebody who is signed in', function (string $surface, string $locale, bool $isVisit): void {
    aloneSignIn();
    aloneDatabaseGone();

    $answer = aloneVisit(ALONE_SURFACES[$surface].'/settings/security', $isVisit);

    $answer->assertStatus(500);
    aloneExpectNoCause($answer);
    $page = alonePage($answer, $isVisit);
    expect($page['component'])->toBe('error')
        ->and($page['props'])->toMatchArray(['status' => 500, 'auth' => ['user' => null, 'permissions' => []], 'stepUp' => null, 'pickedPerson' => null])
        // Nobody can be asked whether this is the sample: rather a ribbon too many than real words taken for a sample or the other way.
        ->and($page['props']['sampleMode'])->toBeTrue()
        ->and($page['props']['prefs']['locale'])->toBe($locale)
        ->and($page['props']['brand']['name_en'])->toBe(BrandTheme::DEFAULT_NAME_EN);
})->with('surfaces')->with('ways');

it('comes without the database, for a guest', function (string $surface, string $locale, bool $isVisit): void {
    aloneDatabaseGone();

    $answer = aloneVisit(ALONE_SURFACES[$surface].'/_alone', $isVisit);

    $answer->assertStatus(500);
    aloneExpectNoCause($answer);
    expect(alonePage($answer, $isVisit))->component->toBe('error')->props->prefs->locale->toBe($locale);
})->with('surfaces')->with('ways');

it('comes without valkey, and without both', function (bool $isDatabaseGone, string $surface, string $locale, bool $isVisit): void {
    aloneValkeyGone();
    if ($isDatabaseGone) {
        aloneDatabaseGone();
    }

    $this->withCookie((string) config('session.cookie'), 'a-session-that-was')->withUnencryptedCookie('appearance', 'dark');
    $answer = aloneVisit(ALONE_SURFACES[$surface].'/settings/security', $isVisit);

    $answer->assertStatus(500);
    aloneExpectNoCause($answer);
    $page = alonePage($answer, $isVisit);
    expect($page['component'])->toBe('error')
        ->and($page['props']['prefs']['locale'])->toBe($locale)
        ->and($page['props']['prefs']['theme'])->toBe('dark');
})->with(['valkey' => [false], 'both' => [true]])->with('surfaces')->with('ways');

it('takes the language, the size of the text and the theme from the cookies', function (bool $isVisit): void {
    aloneSignIn();
    aloneDatabaseGone();
    $this->withUnencryptedCookies(['locale' => 'en', 'dorodi_large_text' => '1', 'appearance' => 'dark', 'dorodi_low_data' => '1']);

    $answer = aloneVisit('/app/settings/security', $isVisit);

    expect(alonePage($answer, $isVisit)['props']['prefs'])->toBe([
        'locale' => 'en', 'locales' => ['bn', 'en'], 'digits' => 'latin', 'number_grouping' => 'lakh',
        'large_text' => true, 'low_data' => true, 'theme' => 'dark',
    ]);
    if (! $isVisit) {
        $answer->assertSee('<html lang="en" class="dark large-text" data-low-data>', false);
    }
})->with('ways');

it('has every shared prop of a usual page, so that no page part falls over a missing one', function (): void {
    $usual = array_keys(alonePage(aloneVisit('/app/_alone/broken', true), true)['props']);
    aloneSignIn();
    aloneDatabaseGone();
    $alone = array_keys(alonePage(aloneVisit('/app/_alone/broken', true), true)['props']);

    expect($alone)->toEqualCanonicalizing($usual)
        ->and(array_diff(array_keys(SharedUiProps::share(request())), $alone))->toBe([]);
});

it('stays the usual page while the database answers: the language of the person counts', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['locale' => 'en', 'ui_chosen' => ['locale']])->save();
    $this->withSession([Auth::guard('web')->getName() => $user->id]);

    $page = alonePage(aloneVisit('/app/_alone/broken', true), true);

    expect($page['props']['prefs']['locale'])->toBe('en')->and($page['props']['auth']['user']['id'])->toBe($user->id);
});

it('keeps what the request has read before the database went away', function (bool $isVisit): void {
    $user = User::factory()->create();
    $user->forceFill(['locale' => 'en', 'ui_chosen' => ['locale']])->save();
    Route::middleware('web')->get('/app/_alone/late', function (): never {
        aloneDatabaseGone();
        throw new RuntimeException(ALONE_SECRET);
    })->defaults('surface', 'patient');
    $this->withSession([Auth::guard('web')->getName() => $user->id]);

    $answer = aloneVisit('/app/_alone/late', $isVisit)->assertStatus(500);

    // Their language, and nothing that would have to be asked for.
    expect(alonePage($answer, $isVisit)['props'])->prefs->locale->toBe('en')->auth->toBe(['user' => null, 'permissions' => []]);
})->with('ways');

it('keeps the plain status of a failed write without the database', function (): void {
    aloneSignIn();
    aloneDatabaseGone();

    $this->withHeaders(['X-Inertia' => 'true'])->post('/app/_alone/form')->assertStatus(500)->assertHeaderMissing('X-Inertia');
});

it('names the last page to a form without Inertia, also without the database', function (): void {
    aloneSignIn();
    aloneDatabaseGone();

    $answer = $this->from('/app/some/form')->post('/app/_alone/form')->assertStatus(500);

    expect(alonePage($answer, false)['props']['lastPage'])->toBe('/app/some/form');
});

it('writes the cause into the log and tells nobody else', function (): void {
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $lines[] = $line;
    });
    aloneSignIn();
    aloneDatabaseGone();

    aloneVisit('/app/settings/security', false)->assertStatus(500);

    expect(collect($lines)->where('level', 'error')->pluck('context.exception')->filter())->not->toBeEmpty();
});

describe('when even that page cannot be made', function (): void {
    beforeEach(fn () => app()->bind(HandleInertiaRequests::class, fn () => new class extends HandleInertiaRequests
    {
        public function rootView(Request $request): string
        {
            throw new RuntimeException(ALONE_SECRET);
        }
    }));

    it('comes as one plain page in both languages, with its status', function (string $surface, bool $isVisit): void {
        $answer = $this->withHeaders($isVisit ? ['X-Inertia' => 'true'] : [])->get(ALONE_SURFACES[$surface].'/_alone/broken');

        $answer->assertStatus(500)->assertHeaderMissing('X-Inertia')
            ->assertHeader('Content-Type', 'text/html; charset=utf-8')
            // Shown again only by asking again, never from a store: it may be fine by then.
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('This page cannot be shown right now.')
            ->assertSee('এই পাতাটি এখন দেখানো যাচ্ছে না।')
            // The same address again.
            ->assertSee('<a href="">', false);
        aloneExpectNoCause($answer);
        $surface === 'patient' ? $answer->assertSee('href="tel:999"', false) : $answer->assertDontSee('999');
        // It stands alone: no file of the build, no script.
        $answer->assertDontSee('<script', false)->assertDontSee('<link', false);
    })->with(['patient', 'console', 'admin'])->with('ways');

    it('leads a form back to its page', function (): void {
        $this->from('/app/some/form?a=1&b="2"')->post('/app/_alone/form')->assertStatus(500)
            ->assertSee('href="/app/some/form?a=1&amp;b=&quot;2&quot;"', false);
    });
});
