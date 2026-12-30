<?php

declare(strict_types=1);

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Ui\SharedUiProps;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Modules\Web\Http\Middleware\HandleSiteRequests;
use App\Modules\Web\Http\Middleware\KeptForAnHour;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10 decisions 5 and 40: the public website never wakes the session, the guard or the remember-me cookie, and
 * nobody can see from a page who asked for it. Only what can fail under the test drivers is asserted: the tests run
 * with the array session store, so "no key in Valkey" would pass whatever the code does.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

/** Every anonymous address of the website: pages, 404s, the redirect, the feeds and the pictures. */
function siteGroupAddresses(): array
{
    $picture = '0193b6f2-7c1a-7000-8000-000000000001';

    return [
        ...array_combine(array_keys(SiteFixtures::PAGES), array_map(fn (array $page): string => $page[0], SiteFixtures::PAGES)),
        'an unknown page' => '/bn/no-such-page',
        'a path no route knows' => '/bn/a/b/c',
        'a path without a language' => '/no-such-page',
        'a search' => '/bn/doctors?q=heart',
        'home' => '/',
        'site.sitemap' => '/sitemap.xml',
        'site.robots' => '/robots.txt',
        'public.media' => "/media/{$picture}",
        'public.media.variant' => "/media/{$picture}/480",
        'public.brand.logo' => "/brand/logo/{$picture}",
    ];
}

dataset('every anonymous address', fn (): array => array_map(fn (string $address): array => [$address], siteGroupAddresses()));

it('never asks who is reading, with a signed-in caller and a counting resolver', function (string $address): void {
    $user = User::factory()->kind('staff')->create(['locale' => 'en', 'low_data_mode' => true, 'large_text' => true]);
    $this->actingAs($user)->withSession(['auth.active_role' => 'ADM']);
    $asked = 0;
    Auth::resolveUsersUsing(function () use (&$asked, $user): User {
        $asked++;

        return $user;
    });

    $this->get($address);

    expect($asked)->toBe(0);
})->with('every anonymous address');

it('counts with a resolver that works: a page of the signed-in surfaces does ask', function (): void {
    $asked = 0;
    Auth::resolveUsersUsing(function () use (&$asked): null {
        $asked++;

        return null;
    });
    Route::middleware('web')->get('/_site-test/asks', fn (Request $request): string => $request->user() === null ? 'guest' : 'user');

    $this->get('/_site-test/asks')->assertOk();

    expect($asked)->toBeGreaterThan(0);
});

it('gives a signed-in caller the bytes of a guest, whatever language and data saving they saved', function (string $address): void {
    $guest = $this->get($address);
    $user = User::factory()->kind('staff')->create(['locale' => 'en', 'low_data_mode' => true, 'large_text' => true]);
    $signedIn = $this->actingAs($user)->withSession(['auth.active_role' => 'ADM', 'errors' => 'x'])->get($address);

    expect($signedIn->getStatusCode())->toBe($guest->getStatusCode())
        ->and(SiteFixtures::withoutToken((string) $signedIn->getContent()))->toBe(SiteFixtures::withoutToken((string) $guest->getContent()));
})->with('every anonymous address');

it('sets no cookie and starts no session', function (string $address): void {
    $answer = $this->withUnencryptedCookies(['remember_web_x' => 'abc', 'laravel_session' => 'abc', 'locale' => 'en'])->get($address);

    expect($answer->headers->getCookies())->toBe([])
        ->and($answer->headers->has('Set-Cookie'))->toBeFalse()
        ->and(app('session')->driver()->isStarted())->toBeFalse();
})->with('every anonymous address');

it('says noindex on every answer while the website is closed to search engines', function (string $address): void {
    $this->get($address)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
})->with('every anonymous address');

it('gives a request of each group no session to use', function (string|array $middleware): void {
    Route::middleware($middleware)->get('/_site-test/session', fn (Request $request): string => $request->hasSession() ? 'session' : 'none');

    expect($this->get('/_site-test/session')->assertOk()->getContent())->toBe('none');
})->with([
    'site' => ['site'],
    'site-feed' => ['site-feed'],
    'the redirect and the pictures' => [[SiteRobotsHeader::class, 'throttle:media']],
]);

it('resolves to no middleware that could start a session, set a cookie or ask for a user', function (): void {
    $forbidden = [StartSession::class, ShareErrorsFromSession::class, EncryptCookies::class, AddQueuedCookiesToResponse::class,
        PreventRequestForgery::class, Authenticate::class, Authorize::class, HandleInertiaRequests::class];
    $names = [...array_keys(SiteFixtures::PAGES), 'home', 'site.fallback', 'site.sitemap', 'site.robots', 'public.media', 'public.media.variant', 'public.brand.logo'];
    $problems = [];

    foreach ($names as $name) {
        $route = Route::getRoutes()->getByName($name);
        expect($route)->not->toBeNull("no route {$name}");
        $classes = array_map(fn (string $middleware): string => explode(':', $middleware)[0], app(Router::class)->gatherRouteMiddleware($route));
        // It refuses nobody and only sets how long a good answer may be kept (plan-WP-15 decision 33).
        $classes = array_values(array_diff($classes, [KeptForAnHour::class]));
        expect($classes[0])->toBe(SiteRobotsHeader::class, "{$name}: the robots header is not the outermost");
        foreach ($classes as $class) {
            foreach ($forbidden as $bad) {
                if (is_a($class, $bad, true)) {
                    $problems[] = "{$name}: {$class}";
                }
            }
        }
    }

    expect($problems)->toBe([]);
});

it('shares exactly its own five props, the same for everyone (pinned, like share() in SharedPropsTest)', function (): void {
    // A page with no props of its own, so that nothing hides behind them.
    Route::middleware('site')->get('{locale}/_site-test/plain', fn () => Inertia::render('website/home'));
    $props = SiteFixtures::page($this->get('/bn/_site-test/plain')->assertOk())['props'];

    expect(array_keys($props))->toEqualCanonicalizing(['errors', 'brand', 'prefs', 'auth', 'sampleMode'])
        ->and(array_keys(SharedUiProps::forSite(Request::create('/bn'))))->toEqualCanonicalizing(['errors', 'brand', 'prefs', 'auth', 'sampleMode'])
        ->and($props['auth'])->toBe(['user' => null, 'permissions' => []])
        ->and($props['errors'])->toBe([])
        ->and($props['sampleMode'])->toBeTrue()
        ->and(array_keys($props['prefs']))->toEqualCanonicalizing(['locale', 'locales', 'digits', 'number_grouping', 'large_text', 'low_data', 'theme']);
});

it('sends the same empty errors and the same empty auth on every page, word for word, to a signed-in caller too', function (string $address): void {
    $this->actingAs(User::factory()->kind('staff')->create())->withSession(['auth.active_role' => 'ADM']);

    $answer = $this->withHeaders(SiteFixtures::visit())->get($address)->assertHeader('X-Inertia', 'true');
    $shared = ['errors', 'brand', 'prefs', 'auth', 'sampleMode'];
    // What the signed-in surfaces share and the website never does; read from share(), so a prop added there later counts.
    $signedInOnly = [...array_diff(array_keys(SharedUiProps::share(Request::create('/bn'))), $shared), 'notices'];

    expect($answer->json('props'))->toHaveKeys($shared)->not->toHaveKeys($signedInOnly)
        ->and(array_intersect(array_keys($answer->json('props')), $signedInOnly))->toBe([])
        ->and($signedInOnly)->toContain('sessionTimeout', 'stepUp')
        ->and((string) $answer->getContent())->toContain('"errors":{}')->toContain('"auth":{"user":null,"permissions":[]}')
        ->and(substr_count((string) $answer->getContent(), '"auth":'))->toBe(1);
})->with([...array_map(fn (array $page): string => $page[0], array_values(SiteFixtures::PAGES)), '/bn/no-such-page', '/bn/a/b/c']);

it('still follows the plain preference cookies of the browser', function (): void {
    $prefs = SiteFixtures::page($this->withUnencryptedCookies(['dorodi_low_data' => '1', 'dorodi_large_text' => '1', 'appearance' => 'dark'])->get('/bn'))['props']['prefs'];

    expect($prefs['low_data'])->toBeTrue()->and($prefs['large_text'])->toBeTrue()->and($prefs['theme'])->toBe('dark');
});

it('does not extend the Inertia middleware of the signed-in surfaces, whose handle() spends the recovery-code notice', function (): void {
    expect(is_subclass_of(HandleSiteRequests::class, HandleInertiaRequests::class))->toBeFalse();
});

it('starts no render server unless the environment asks for one (decision 3)', function (): void {
    expect(config('inertia.ssr.enabled'))->toBeFalse();
});
