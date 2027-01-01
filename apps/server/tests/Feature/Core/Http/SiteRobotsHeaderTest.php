<?php

declare(strict_types=1);

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FactorsFixtures;

/*
 * The Core middleware of the public website and the public picture routes (plan-WP-10 "Shared base" item 5, decisions
 * 5 and 12). While IndexingRule says no it puts `X-Robots-Tag: noindex, nofollow` on EVERY answer that passes it: a
 * page, a redirect, a 404, a 429 and an error answer alike. And it sets the site mark (the request attribute named by
 * SiteRobotsHeader::SITE_REQUEST) before the next middleware runs, so everything behind it knows the request is a
 * public one and never asks who is reading.
 *
 * The probe routes live outside the `web` group, like the website's own groups will: no session, no Inertia.
 */

/**
 * The middleware behind SiteRobotsHeader on the probe routes. It reports what it saw of the mark BEFORE it handed the
 * request on, so the tests read the mark as the next middleware meets it, not as the controller does.
 */
final class SiteRobotsProbeNext
{
    public function handle(Request $request, Closure $next): Response
    {
        $seen = var_export($request->attributes->get(SiteRobotsHeader::SITE_REQUEST), true);
        $response = $next($request);
        $response->headers->set('X-Probe-Mark-Seen-By-Next', $seen);

        return $response;
    }
}

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);

    Route::middleware([SiteRobotsHeader::class, SiteRobotsProbeNext::class])->group(function (): void {
        Route::get('/_test/site-robots/ok', fn (): string => 'a public page');
        Route::get('/_test/site-robots/missing', fn () => abort(404));
        Route::get('/_test/site-robots/moved', fn () => redirect('/_test/site-robots/ok'));
        Route::get('/_test/site-robots/broken', fn () => throw new RuntimeException('planted failure'));
        Route::get('/_test/site-robots/limited', fn (): string => 'a public page')->middleware('throttle:2,1');
    });
    Route::get('/_test/site-robots/unmarked', fn (Request $request): string => var_export(SiteRobotsHeader::isSiteRequest($request), true))
        ->middleware(SiteRobotsProbeNext::class);
});

/** Saves the two settings IndexingRule reads; only a value that differs from the defaults (on, off) is saved. */
function siteRobotsCell(bool $sampleMode, bool $indexing): void
{
    test()->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();
    $settings = app(SettingsService::class);
    if (! $sampleMode) {
        $settings->set('system.sample_mode', false, SettingScope::global(), 'Going live in the test');
    }
    if ($indexing) {
        $settings->set('site.indexing_enabled', true, SettingScope::global(), 'The owner opens the site to search engines');
    }
    app()->forgetScopedInstances();
    // The probe calls below are anonymous, as every website request is.
    app('auth')->forgetGuards();
}

dataset('site robots answers', [
    'a 200' => ['/_test/site-robots/ok', 200],
    'a 404' => ['/_test/site-robots/missing', 404],
    'a 302' => ['/_test/site-robots/moved', 302],
    'a 500' => ['/_test/site-robots/broken', 500],
]);

it('puts noindex, nofollow on every answer while the build may not be indexed', function (bool $sampleMode, bool $indexing, string $path, int $status): void {
    siteRobotsCell($sampleMode, $indexing);

    $response = $this->get($path);

    $response->assertStatus($status);
    expect($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
})->with([
    'sample mode on, indexing off (the defaults)' => [true, false],
    'sample mode on, indexing on' => [true, true],
    'sample mode off, indexing off' => [false, false],
])->with('site robots answers');

it('puts no robots header on any answer once sample mode is off and indexing is on', function (string $path, int $status): void {
    siteRobotsCell(sampleMode: false, indexing: true);

    $response = $this->get($path);

    $response->assertStatus($status);
    expect($response->headers->has('X-Robots-Tag'))->toBeFalse();
})->with('site robots answers');

it('puts the header on a 429 as well: the answer of an inner limiter passes it on the way out', function (): void {
    $this->get('/_test/site-robots/limited')->assertOk();
    $this->get('/_test/site-robots/limited')->assertOk();

    $response = $this->get('/_test/site-robots/limited');

    $response->assertStatus(429);
    expect($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('puts the header on a JSON answer and on a HEAD answer too', function (): void {
    expect($this->getJson('/_test/site-robots/missing')->assertStatus(404)->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($this->call('HEAD', '/_test/site-robots/ok')->assertOk()->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
});

it('sets the site mark before the next middleware runs, on a 200 and on a 404', function (string $path, int $status): void {
    $response = $this->get($path);

    $response->assertStatus($status);
    expect($response->headers->get('X-Probe-Mark-Seen-By-Next'))->toBe('true');
})->with([
    'a 200' => ['/_test/site-robots/ok', 200],
    'a 404' => ['/_test/site-robots/missing', 404],
]);

it('names the mark with one constant and reads it with isSiteRequest()', function (): void {
    $marked = Request::create('/bn');
    $marked->attributes->set(SiteRobotsHeader::SITE_REQUEST, true);
    $truthy = Request::create('/bn');
    $truthy->attributes->set(SiteRobotsHeader::SITE_REQUEST, 'yes');

    expect(SiteRobotsHeader::SITE_REQUEST)->toBeString()->not->toBe('')
        ->and(SiteRobotsHeader::isSiteRequest($marked))->toBeTrue()
        ->and(SiteRobotsHeader::isSiteRequest(Request::create('/bn')))->toBeFalse()
        // Only the middleware's own `true` counts, never a value something else put there.
        ->and(SiteRobotsHeader::isSiteRequest($truthy))->toBeFalse();
});

it('leaves a request that never passed it unmarked, and its answer stays out of every search', function (): void {
    $response = $this->get('/_test/site-robots/unmarked');

    $response->assertOk()->assertSee('false');
    expect($response->headers->get('X-Probe-Mark-Seen-By-Next'))->toBe('NULL')
        ->and($response->headers->get('X-Robots-Tag'))->toBe(SiteRobotsHeader::CLOSED);
});
