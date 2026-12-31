<?php

declare(strict_types=1);

use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Http\Middleware\SignedPlayAddress;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Http\Middleware\HandleAppearance;
use App\Modules\Web\Http\Middleware\HandleSiteRequests;
use App\Modules\Web\Http\Middleware\KeptForAnHour;
use App\Modules\Web\Http\Middleware\SaysOnlyEnough;
use App\Modules\Web\Http\Middleware\SiteLocale;
use App\Modules\Web\Http\Middleware\SiteSecurityHeaders;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\ArrayDoctorWorld;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * plan-WP-10, the route table: which route answers which address, with which middleware. The two fallback routes match
 * almost everything, so most of this file proves what they must NOT take.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    SiteFixtures::content();
});

const SITE_ROUTES = [
    'home' => ['/', [SiteRobotsHeader::class, 'throttle:site']],
    'site.home' => ['{locale}', ['site']],
    'site.services' => ['{locale}/services', ['site']],
    'site.faq' => ['{locale}/faq', ['site']],
    'site.blog' => ['{locale}/blog', ['site']],
    'site.blog.post' => ['{locale}/blog/{slug}', ['site']],
    'site.legal' => ['{locale}/legal', ['site']],
    'site.legal.consent' => ['{locale}/legal/consent', ['site']],
    'site.legal.page' => ['{locale}/legal/{slug}', ['site']],
    'site.doctors' => ['{locale}/doctors', ['site', 'throttle:site_search']],
    'site.doctors.show' => ['{locale}/doctors/{doctor}', ['site']],
    'site.videos' => ['{locale}/videos', ['site']],
    'site.videos.show' => ['{locale}/videos/{video}', ['site']],
    // plan-WP-15 decisions 32 and 33: the one form of the website, and a page that may be kept for an hour.
    'site.contact' => ['{locale}/contact', ['site']],
    'site.contact.store' => ['{locale}/contact', ['site', SaysOnlyEnough::class, 'throttle:contact']],
    'site.emergency' => ['{locale}/emergency', [KeptForAnHour::class, 'site']],
    'site.page' => ['{locale}/{slug}', ['site']],
    'site.fallback' => ['{sitePath}', ['site']],
    'site.sitemap' => ['sitemap.xml', ['site-feed']],
    'site.robots' => ['robots.txt', ['site-feed']],
    'public.media.variant' => ['media/{file}/{width}', [SiteRobotsHeader::class, 'throttle:media']],
    'public.media' => ['media/{file}', [SiteRobotsHeader::class, 'throttle:media']],
    'public.brand.logo' => ['brand/logo/{file}', [SiteRobotsHeader::class, 'throttle:media']],
    'public.video.play' => ['media/videos/{file}', [SiteRobotsHeader::class, SignedPlayAddress::class, 'throttle:site_video']],
    'public.video.captions' => ['media/video-captions/{video}', [SiteRobotsHeader::class, 'throttle:site_video']],
    'public.video.cover' => ['media/video-covers/{video}/{width}', [SiteRobotsHeader::class, 'throttle:media']],
    // The photo of a listed doctor (plan-WP-11 decision 18).
    'doctors.photo' => ['doctor-media/{file}', [SiteRobotsHeader::class, 'throttle:media']],
    'doctors.photo.small' => ['doctor-media/{file}/small', [SiteRobotsHeader::class, 'throttle:media']],
];

/** The name (or address) of the route that answers GET $path: 'none' for no route, '405' for one that takes another method. */
function siteRouteOf(string $path, string $method = 'GET'): string
{
    try {
        $route = Route::getRoutes()->match(Request::create($path, $method));
    } catch (NotFoundHttpException) {
        return 'none';
    } catch (MethodNotAllowedHttpException) {
        return '405';
    }

    return $route->getName() ?? $route->uri();
}

/** An address the route takes, each parameter filled with the first sample value its own pattern allows; null when none does. */
function siteAddressFor(RoutingRoute $route): ?string
{
    $values = ['0193b6f2-7c1a-7000-8000-000000000001', 'sample', 'pin.max_attempts', '1', '480', 'a/b', 'success', '01JZX4K7Q2W9N5R8T3V6B1C0DE', 'bn', 'notes', 'loyalty', 'soap', '2027-01-15', 'csv'];
    $fill = function (array $parameter) use ($route, $values): string {
        $pattern = $route->wheres[$parameter[1]] ?? '[^/]+';

        return (string) Arr::first($values, fn (string $value): bool => preg_match('#^(?:'.$pattern.')$#', $value) === 1);
    };
    $path = '/'.ltrim((string) preg_replace_callback('/\{(\w+)[^}]*\}/', $fill, $route->uri()), '/');

    return $route->matches(Request::create($path, $route->methods()[0])) ? $path : null;
}

function siteIsWebsite(string $name): bool
{
    return $name === 'home' || str_starts_with($name, 'site.');
}

it('has each route of the table with exactly its address and middleware, for GET only but the one form', function (string $name): void {
    [$uri, $middleware] = SITE_ROUTES[$name];
    $route = Route::getRoutes()->getByName($name);

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe($uri)
        ->and($route->methods())->toBe($name === 'site.contact.store' ? ['POST'] : ['GET', 'HEAD'])
        ->and($route->gatherMiddleware())->toBe($middleware)
        ->and($route->isFallback)->toBe(in_array($name, ['site.page', 'site.fallback'], true));
})->with(array_keys(SITE_ROUTES));

it('has no website route outside the table', function (): void {
    $found = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (array_intersect($route->gatherMiddleware(), ['site', 'site-feed', SiteRobotsHeader::class]) !== []) {
            $found[] = (string) $route->getName();
        }
    }

    expect($found)->toEqualCanonicalizing(array_keys(SITE_ROUTES));
});

it('runs the middleware of a page in the order of the plan, the search limiter last of all', function (string $name, array $last): void {
    $resolved = array_map(
        fn (string $middleware): string => $middleware,
        app(Router::class)->gatherRouteMiddleware(Route::getRoutes()->getByName($name)),
    );

    expect($resolved)->toBe([
        SiteRobotsHeader::class, SiteSecurityHeaders::class, SetCacheHeaders::class.':private;no_cache;etag', SiteLocale::class, HandleAppearance::class,
        HandleSiteRequests::class, AddLinkHeadersForPreloadedAssets::class, ThrottleRequests::class.':site', ...$last,
    ]);
})->with([
    'a page' => ['site.home', []],
    'the wide fallback' => ['site.fallback', []],
    'the doctor list' => ['site.doctors', [ThrottleRequests::class.':site_search']],
]);

it('gives each address its page', function (string $name): void {
    [$address, $component] = SiteFixtures::PAGES[$name];

    expect(siteRouteOf($address))->toBe($name)
        ->and(siteRouteOf(str_replace('/bn', '/en', $address)))->toBe($name)
        ->and(SiteFixtures::page($this->get($address)->assertOk())['component'])->toBe($component);
})->with(array_keys(SiteFixtures::PAGES));

it('sends every other path outside the signed-in areas to the website 404', function (string $path): void {
    expect(siteRouteOf($path))->toBe('site.fallback');
})->with([
    '/no-such-page', '/fr', '/fr/about', '/bn/a/b', '/bn/About', '/bn/about.html', '/bn/blog/A', '/bn/legal/a/b', '/bn/doctors/a/b',
    // Not a signed-in area, only the same first letters.
    '/apple', '/apps', '/administrator', '/apiary', '/upload', '/mediation', '/branding', '/builder', '/developers', '/locales', '/sessions',
    '/bn/'.str_repeat('a', 81), '/wp-login.php', '/.env', '/bn/%E0%A6%95',
]);

it('takes no path of another area', function (string $path): void {
    expect(siteIsWebsite(siteRouteOf($path)))->toBeFalse(siteRouteOf($path));
})->with([
    '/app', '/app/no-such-page', '/console', '/console/no-such-page', '/admin', '/admin/no-such-page', '/api', '/api/v1/no-such-thing',
    '/dev', '/dev/ui-kit', '/horizon', '/horizon/x/y', '/storage/x', '/sanctum/x', '/broadcasting/x', '/_inertia/x', '/build/assets/gone.js',
    '/brand/gone.png', '/brand/logo/x', '/media', '/media/x', '/media/x/y/z', '/up', '/up/x',
]);

it('takes a picture copy by a width of two to four digits only', function (string $width, string $answer): void {
    expect(siteRouteOf('/media/0193b6f2-7c1a-7000-8000-000000000001/'.$width))->toBe($answer);
})->with([['48', 'public.media.variant'], ['1920', 'public.media.variant'], ['4', 'none'], ['19200', 'none'], ['wide', 'none']]);

it('keeps the pieces of a video and the copies of a picture apart: an id is an id, a width is a number (group V)', function (string $path, string $answer): void {
    expect(siteRouteOf($path))->toBe($answer);
})->with([
    ['/media/videos/0193b6f2-7c1a-7000-8000-000000000001', 'public.video.play'],
    ['/media/videos/480', 'none'],
    ['/media/0193b6f2-7c1a-7000-8000-000000000001/480', 'public.media.variant'],
    ['/media/0193b6f2-7c1a-7000-8000-000000000001/0193b6f2-7c1a-7000-8000-000000000001', 'none'],
    ['/media/video-covers/0193b6f2-7c1a-7000-8000-000000000001/480', 'public.video.cover'],
    ['/media/video-covers/480', 'none'],
    ['/media/video-covers/0193b6f2-7c1a-7000-8000-000000000001/4', 'none'],
    ['/media/video-covers/0193b6f2-7c1a-7000-8000-000000000001/19200', 'none'],
    ['/bn/videos/0193b6f2-7c1a-7000-8000-000000000001', 'site.videos.show'],
    ['/bn/videos/first-video', 'site.fallback'],
]);

it('takes a doctor address of at most 80 characters', function (): void {
    expect(siteRouteOf('/bn/doctors/'.str_repeat('a', 80)))->toBe('site.doctors.show')
        ->and(siteRouteOf('/bn/doctors/'.str_repeat('a', 81)))->toBe('site.fallback');
});

it('leaves every other GET route its own addresses', function (): void {
    $taken = [];
    $untried = [];
    $tried = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = $route->getName() ?? $route->uri();
        if (! in_array('GET', $route->methods(), true) || siteIsWebsite($name)) {
            continue;
        }
        $address = siteAddressFor($route);
        if ($address === null) {
            $untried[] = $route->uri();

            continue;
        }
        $tried++;
        if (siteIsWebsite(siteRouteOf($address))) {
            $taken[] = "{$address} of {$name}";
        }
    }

    expect($taken)->toBe([])->and($untried)->toBe([])->and($tried)->toBeGreaterThan(30);
});

it('leaves every address that takes no GET its 405: a new one outside the known areas joins SiteNotFoundController::POST_ONLY', function (): void {
    $taken = [];
    $refused = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('GET', $route->methods(), true)) {
            continue;
        }
        $address = siteAddressFor($route);
        expect($address)->not->toBeNull('no sample value fits '.$route->uri());
        $answer = siteRouteOf((string) $address);
        $refused += $answer === '405' ? 1 : 0;
        // The one form of the website has its own page at the same address.
        if (siteIsWebsite($answer) && $route->getName() !== 'site.contact.store') {
            $taken[] = $route->methods()[0]." {$address}";
        }
    }

    expect($taken)->toBe([])->and($refused)->toBeGreaterThan(5);
    $this->get('/locale')->assertStatus(405);
});

it('lets a page a later package registers win over both fallback routes, whenever it comes', function (): void {
    expect(siteRouteOf('/bn/careers'))->toBe('site.page')->and(siteRouteOf('/bn/help/now'))->toBe('site.fallback');

    Route::middleware('site')->get('{locale}/careers', fn (): string => 'the careers page')->where('locale', 'bn|en')->name('late.careers');
    Route::middleware('site')->get('{locale}/help/now', fn (): string => 'help')->where('locale', 'bn|en')->name('late.help');

    expect($this->get('/bn/careers')->assertOk()->getContent())->toBe('the careers page')
        ->and($this->get('/en/help/now')->assertOk()->getContent())->toBe('help')
        ->and(siteRouteOf('/bn/about'))->toBe('site.page')
        ->and(siteRouteOf('/bn/help/later'))->toBe('site.fallback');
});

it('answers the same from a cached route table', function (): void {
    Route::middleware('site')->get('{locale}/contact', fn (): string => 'x')->where('locale', 'bn|en')->name('late.contact');
    Route::getRoutes()->refreshNameLookups();
    $compiled = Route::getRoutes()->compile();
    $table = (new CompiledRouteCollection($compiled['compiled'], $compiled['attributes']))->setRouter(app(Router::class))->setContainer(app());
    $name = fn (string $path): ?string => $table->match(Request::create($path))->getName();

    expect($name('/bn/contact'))->toBe('late.contact')
        ->and($name('/bn/about'))->toBe('site.page')
        ->and($name('/bn/a/b/c'))->toBe('site.fallback')
        ->and($name('/apple'))->toBe('site.fallback')
        ->and($name('/robots.txt'))->toBe('site.robots')
        ->and($name('/admin/cms/pages'))->toBe('admin.cms.pages')
        ->and(fn () => $name('/admin/no-such-page'))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $name('/locale'))->toThrow(MethodNotAllowedHttpException::class);
});

it('shows only a public doctor, by id', function (): void {
    $world = new ArrayDoctorWorld;
    $shown = $world->publicDoctor('Shown Doctor', null);
    $hidden = $world->hiddenDoctors();
    app()->instance(PublicDoctorDirectory::class, $world->directory());

    $this->get("/bn/doctors/{$shown}")->assertOk();
    foreach ([...$hidden, 'no-such-doctor', '0193b6f2-7c1a-7000-8000-00000000ffff'] as $id) {
        $this->get("/bn/doctors/{$id}")->assertNotFound();
    }
});

it('gives a text one address: home and services are no page under their slug', function (string $slug): void {
    foreach (CmsFixtures::pair('page', $slug) as $entry) {
        CmsFixtures::publish($entry, CmsFixtures::newest($entry));
    }

    expect(siteRouteOf("/bn/{$slug}"))->toBe($slug === 'home' ? 'site.page' : 'site.services');
    $this->get("/bn/{$slug}")->assertStatus($slug === 'home' ? 404 : 200);
})->with(['home', 'services']);

it('is closed to search engines in robots.txt, and has no sitemap yet', function (): void {
    $robots = $this->get('/robots.txt')->assertOk();
    $sitemap = $this->get('/sitemap.xml')->assertNotFound();

    expect((string) $robots->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($robots->getContent())->toBe("User-agent: *\nDisallow: /\n")
        ->and($sitemap->getContent())->toBe('')
        ->and($sitemap->headers->has('Vary') ? $sitemap->headers->get('Vary') : '')->not->toContain('X-Inertia')
        // A file in public/ would be served by the web server and this route never asked.
        ->and(is_file(base_path('public/robots.txt')))->toBeFalse();
});
