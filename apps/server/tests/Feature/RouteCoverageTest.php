<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
 * Every route is behind a permission or on a short named public list (plan-WP-07 decision 35, spec/03 section 8.2,
 * FR-FND-01 deny by default). The lead re-runs this file after the sign-in routes land (plan-WP-07 step 4): a new
 * guest route belongs on PERMS_ROUTE_PUBLIC with its reason, every other route carries `auth` + a permission (`can:<key>`)
 * or a policy (`can:<ability>,<model>`).
 */

/**
 * Routes anyone may call, each with its reason. Keyed by a regex over "METHOD uri" (uri without the leading slash),
 * so the sign-in routes of the plan's route table are named before they exist.
 */
const PERMS_ROUTE_PUBLIC = [
    '#^GET /$#' => 'the website redirect to /{locale}',
    '#^GET up$#' => 'liveness for the load balancer (bootstrap/app.php health)',
    '#^GET api/v1/health$#' => 'health checks; EnsureHealthAccess asks for the health token',
    '#^POST policy-reports$#' => 'a browser says what the policy of a page stopped: no session, small, twenty a minute, nothing of a person kept (plan-WP-25 decision 24)',
    '#^POST locale$#' => 'the language toggle (plan-WP-06 decision 17), CSRF and throttle',
    '#^(GET|POST) broadcasting/auth$#' => 'the broadcaster authorises each private channel itself (routes/channels.php)',
    '#^GET sanctum/csrf-cookie$#' => 'Sanctum sets the CSRF cookie only (no stateful API, R8)',
    '#^(GET|PUT) storage/\{path\}$#' => 'local disk serving: the framework checks a signed URL on every request',
    // plan-WP-07 route table, guest routes (decisions 6, 7, 36, R1, R12, R14).
    '#^(GET|POST) (app|console|admin)/sign-in(/.*)?$#' => 'sign-in pages and their steps (guest-surface)',
    '#^(GET|POST) app/sign-up(/.*)?$#' => 'patient sign-up steps (sign-up ticket in the session)',
    '#^(GET|POST) app/pin/forgot(/.*)?$#' => 'patient PIN reset by phone code (R1: patient side only)',
    '#^(GET|POST) freeze/\{[a-z_]+\}$#' => 'the "this was not me" link: signed, single use, confirm page then POST (R12)',
    '#^POST api/v1/auth/(otp/request|otp/verify|register|pin/verify|pin/reset|staff/otp/verify|two-factor/challenge|gates/set-pin|gates/consent|gates/keep-account)$#' => 'app sign-in steps (spec/05 PUBLIC rows, each limited; the gates carry the second-step ticket, plan-WP-07 departure; keep-account is plan-WP-08 decision 51)',
    '#^GET api/v1/consent-texts/current$#' => 'the published sign-up texts the apps show before register (R14)',
    // plan-WP-09 route table, the six public routes (decisions 28, 44, 45): pictures outside the web group (throttle
    // media, per IP), the app configuration and the CMS reads (throttle public).
    '#^GET brand/logo/\{file\}$#' => 'a logo a brand save named (public-media, no session, no cookie; decision 28)',
    '#^GET media/\{file\}$#' => 'a live CMS original (public-media, no session, no cookie; decisions 28 and 44)',
    '#^GET media/\{file\}/\{width\}$#' => 'a smaller copy of a live CMS original (no session, no cookie; plan-WP-10 decision 32)',
    '#^GET media/videos/\{file\}$#' => 'a piece of a public health video (signed address, no session, no cookie; plan-WP-10 decision 24a)',
    '#^GET media/video-captions/\{video\}$#' => 'the subtitles of a public health video (no session, no cookie; plan-WP-23b, asked again at every request)',
    '#^GET media/video-covers/\{video\}/\{width\}$#' => 'the cover of a public health video (no session, no cookie; plan-WP-10 decision 24b)',
    // plan-WP-10 route table: the public website, no session, nobody asked who is reading (decision 5).
    '#^GET \{locale\}$#' => 'the website home',
    '#^GET \{locale\}/(services|faq|blog|legal|legal/consent|doctors|videos|emergency)$#' => 'website pages from live CMS entries, the public doctor list and the public health videos',
    '#^(GET|POST) \{locale\}/contact$#' => 'who we are, and a message to us without a login (throttle contact, a sealed token, nothing is sent; plan-WP-15 decision 32)',
    '#^GET \{locale\}/videos/\{video\}$#' => 'one public health video',
    '#^GET \{locale\}/(blog|legal)/\{slug\}$#' => 'one live post or legal text, else the common 404',
    '#^GET \{locale\}/doctors/\{doctor\}$#' => 'one public doctor, else the common 404',
    '#^GET \{locale\}/\{slug\}$#' => 'one live CMS page, else the common 404 (fallback route)',
    '#^GET \{sitePath\}$#' => 'the website 404 for every path outside the signed-in areas (fallback route, decision 15)',
    '#^GET (sitemap\.xml|robots\.txt)$#' => 'the two files search engines read (decision 13)',
    '#^GET api/v1/meta/app-config$#' => 'what every app reads before sign-in: brand, minimum versions, app lock (decision 28)',
    '#^GET api/v1/cms/(pages/\{slug\}|posts|posts/\{slug\})$#' => 'published website pages and posts (spec/05 M15, decision 45)',
    // plan-WP-08 route table, group D2 (decision 37): the support number move of a guest who lost the old SIM.
    '#^(GET|POST) app/lost-number(/(code|verify|change-number))?$#' => 'the lost-number page: a code to the new number, then a form with the single-use ticket (guest-surface)',
    '#^POST api/v1/phone-change-requests(/(code|verify))?$#' => 'the same three steps in the patient app, each limited; the ticket rides in the body',
    '#^(GET|POST) phone-move/object/\{[a-z_]+\}$#' => 'the "this was not me" link of the SMS to the old number: single use, confirm page then POST',
    // plan-WP-11 decision 48: what a guest reads of doctors (throttle public), and their photos outside the web group.
    '#^GET api/v1/(specialities|doctors|doctors/\{id\})$#' => 'the public list of specialities and bookable doctors (spec/05 1.5)',
    // plan-WP-12, routes: what somebody in danger, or before a sign-in, may ask. None of the four answers is kept (no-store).
    '#^GET api/v1/doctors/\{id\}/slots$#' => 'the free times of a bookable doctor (throttle public)',
    '#^GET api/v1/emergency-help$#' => 'who to call and where to go (throttle public; decision 9)',
    '#^GET api/v1/emergency-help/areas$#' => 'the names of the districts and upazilas, to pick a place on the emergency page (throttle public; decision 9)',
    '#^GET api/v1/doctors/\{id\}/reviews$#' => 'the published words about a doctor, without a name (throttle public; plan-WP-15 decision 38)',
    '#^GET api/v1/emergency-info$#' => 'the same for the phone to keep (throttle public, cached; plan-WP-15 decision 33)',
    '#^POST api/v1/danger-checks$#' => 'the danger check of a guest: judged, never stored (throttle danger_check; decisions 7 and 11)',
    // plan-WP-13, "Routes": the bank and a browser that comes from it. Nothing that is sent there is believed; it only makes us ask the bank.
    '#^POST webhooks/sslcommerz/ipn$#' => 'the notice of the payment company (throttle webhooks; decision 11)',
    '#^POST webhooks/livekit$#' => 'the notice of the call server, signed over its own body and believed in nothing (throttle webhook_calls; plan-WP-16 decision 9)',
    '#^(GET|POST) payments/sslcommerz/return/\{result\}$#' => 'the way back from the page of the bank, sent without our cookie (throttle public; decision 10)',
    // plan-WP-17 decisions 32 to 35: a pharmacy asks whether a paper is ours; no session, nothing about the patient without the number of the paper.
    '#^(GET|POST) \{locale\}/rx/\{code\}/\{version\}$#' => 'the page behind the QR of a prescription (throttle qr_verify; wrong numbers are counted)',
    '#^(GET|POST) console/sign-up(/.*)?$#' => 'the public doctor sign-up: a number, a code, then the account with the single-use ticket (guest-surface; plan-WP-11 decision 5)',
    '#^GET doctor-media/\{file\}(/small)?$#' => 'the photo of a bookable doctor (public-media, no session, no cookie; decision 18)',
];

/** Routes a signed-in user may always call on the own session, whatever roles they hold (a user without roles must still sign out). */
const PERMS_ROUTE_SELF_SERVICE = [
    '#^POST sign-out$#' => 'ends the own session',
    '#^POST session/keepalive$#' => 'keeps the own session (decision 27)',
    '#^POST api/v1/auth/logout$#' => 'ends the own app token',
];

/** Package routes guarded by the package's own gate middleware (class must be on the route). */
const PERMS_ROUTE_PACKAGE_GATES = [
    '#^(GET|POST|DELETE) horizon(/.*)?$#' => 'Laravel\Horizon\Http\Middleware\Authenticate',
    '#^GET _inertia/devtools(/.*)?$#' => 'Inertia\DevTools\Http\Authorize',
];

/** Words no route path or name may hold (decision 35, RT-18, T58), with the one place each is allowed. */
const PERMS_ROUTE_FORBIDDEN_WORDS = [
    'password' => null,
    'passkey' => null,
    'two-factor-challenge' => null,
    'reset-password' => null,
    'verify-email' => null,
    'register' => '#^api/v1/auth/register$#',
    // The route table's patient PIN reset is the one "forgot" (R1); Fortify's forgot-password is gone.
    'forgot' => '#^app/pin/forgot(/.*)?$#',
    'seed' => null,
    'migrate' => null,
    'artisan' => null,
];

function permsRouteMatches(array $patterns, string $subject): ?string
{
    foreach ($patterns as $pattern => $value) {
        if (preg_match($pattern, $subject) === 1) {
            return $value;
        }
    }

    return null;
}

/** @return list<string> each method of the route as "METHOD uri", HEAD left out (it follows GET) */
function permsRouteSubjects(RoutingRoute $route): array
{
    $uri = $route->uri() === '/' ? '/' : ltrim($route->uri(), '/');

    return array_values(array_map(
        fn (string $method): string => "{$method} {$uri}",
        array_filter($route->methods(), fn (string $m): bool => $m !== 'HEAD'),
    ));
}

/** @return list<string> the problems of a set of routes (empty = every route covered) */
function permsRouteProblems(iterable $routes): array
{
    $problems = [];
    foreach ($routes as $route) {
        $uri = ltrim($route->uri(), '/');
        $name = (string) $route->getName();
        $middleware = array_map('strval', $route->gatherMiddleware());

        foreach (PERMS_ROUTE_FORBIDDEN_WORDS as $word => $allowedAt) {
            $inPath = str_contains(strtolower($uri), $word);
            $inName = str_contains(strtolower($name), $word);
            if (($inPath || $inName) && ($allowedAt === null || preg_match($allowedAt, $uri) !== 1)) {
                $problems[] = "{$uri} ({$name}): holds the forbidden word '{$word}'";
            }
        }
        if (preg_match('#sample.*reset|reset.*sample#i', $uri.' '.$name) === 1) {
            $problems[] = "{$uri} ({$name}): a sample reset route (T58: shell only)";
        }

        $hasAuth = array_filter($middleware, fn (string $m): bool => $m === 'auth' || str_starts_with($m, 'auth:')
            || str_starts_with($m, 'Illuminate\Auth\Middleware\Authenticate')) !== [];
        // `can_any:<keys>` (plan-WP-09 decision 46, App\Core\Http\Middleware\CanAny) is a permission check too.
        $hasPermission = array_filter($middleware, fn (string $m): bool => str_starts_with($m, 'can:')
            || str_starts_with($m, 'can_any:')
            || str_starts_with($m, 'Illuminate\Auth\Middleware\Authorize:')) !== [];

        foreach (permsRouteSubjects($route) as $subject) {
            if (str_starts_with($name, 'dev.') && str_starts_with($uri, 'dev/')) {
                continue; // dev-only routes: registered only on a developer PC behind their own locks (plan-WP-06 R10, WP-07 R22)
            }
            if (permsRouteMatches(PERMS_ROUTE_PUBLIC, $subject) !== null) {
                continue;
            }
            $gate = permsRouteMatches(PERMS_ROUTE_PACKAGE_GATES, $subject);
            if ($gate !== null) {
                if (! in_array($gate, $middleware, true)) {
                    $problems[] = "{$subject}: the package gate {$gate} is missing";
                }

                continue;
            }
            if (permsRouteMatches(PERMS_ROUTE_SELF_SERVICE, $subject) !== null) {
                if (! $hasAuth) {
                    $problems[] = "{$subject}: a self-service route without auth";
                }

                continue;
            }
            if (! $hasAuth || ! $hasPermission) {
                $problems[] = "{$subject} ({$name}): needs auth and a permission or policy middleware, or a place on the public list";
            }
        }
    }

    return $problems;
}

it('finds every registered route public by name or behind auth and a permission (decision 35)', function (): void {
    // The dev routes register only on a developer PC: open their locks so they are walked too.
    uiKitEnvironment('local', true, true);
    uiKitRegister();

    $routes = Route::getRoutes()->getRoutes();

    expect(count($routes))->toBeGreaterThan(5)
        ->and(permsRouteProblems($routes))->toBe([]);
});

it('fails a planted route with no permission, a forbidden word and a sample reset route', function (): void {
    Route::middleware('web')->get('/admin/perms-planted', fn () => 'x')->name('perms.planted');
    Route::middleware(['web', 'auth'])->get('/admin/perms-auth-only', fn () => 'x')->name('perms.auth-only');
    Route::middleware(['web', 'auth', 'can:foundation.roles.manage'])->post('/admin/forgot-password', fn () => 'x');
    Route::middleware(['web', 'auth', 'can:foundation.roles.manage'])->post('/admin/sample/reset', fn () => 'x');
    Route::middleware('web')->post('/sign-out', fn () => 'x');
    Route::middleware(['web', 'auth', 'can:foundation.roles.manage'])->get('/admin/perms-covered', fn () => 'x');

    $planted = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $r): bool => in_array($r->uri(), [
        'admin/perms-planted', 'admin/perms-auth-only', 'admin/forgot-password', 'admin/sample/reset', 'sign-out', 'admin/perms-covered',
    ], true));

    expect(permsRouteProblems($planted))->toEqualCanonicalizing([
        'GET admin/perms-planted (perms.planted): needs auth and a permission or policy middleware, or a place on the public list',
        'GET admin/perms-auth-only (perms.auth-only): needs auth and a permission or policy middleware, or a place on the public list',
        "admin/forgot-password (): holds the forbidden word 'password'",
        "admin/forgot-password (): holds the forbidden word 'forgot'",
        'admin/sample/reset (): a sample reset route (T58: shell only)',
        'POST sign-out: a self-service route without auth',
    ]);
});

it('keeps the starter kit sign-in routes out (RT-18)', function (): void {
    $uris = array_map(fn (RoutingRoute $r): string => $r->uri(), Route::getRoutes()->getRoutes());

    expect(array_values(array_filter($uris, fn (string $u): bool => preg_match('#^(login|logout|register|dashboard|settings|user|api/v1/user|two-factor|forgot-password|reset-password|email|confirm-password|passkeys?)(/|$)#', $u) === 1)))->toBe([]);
});

/**
 * The admin session chain of plan-WP-09 (route table, decisions 46 and 54): every signed-in admin route, page or
 * write, is behind sign-in, a live device session, the admin surface, the idle limit and a named limiter.
 *
 * @return list<string> the problems (empty = every admin route carries the chain)
 */
function permsRouteAdminChainProblems(iterable $routes): array
{
    $chain = ['auth', 'device-session', 'surface:admin', 'idle'];
    $problems = [];
    foreach ($routes as $route) {
        $uri = ltrim($route->uri(), '/');
        if (preg_match('#^admin(/|$)#', $uri) !== 1 || preg_match('#^admin/sign-in(/|$)#', $uri) === 1) {
            continue;
        }
        $middleware = array_map('strval', $route->gatherMiddleware());
        foreach ($chain as $needed) {
            if (! in_array($needed, $middleware, true)) {
                $problems[] = implode('|', $route->methods())." {$uri}: no {$needed}";
            }
        }
        if (array_filter($middleware, fn (string $m): bool => str_starts_with($m, 'throttle:')) === []) {
            $problems[] = implode('|', $route->methods())." {$uri}: no named limiter";
        }
    }

    return $problems;
}

it('puts every signed-in admin route behind the admin session chain and a named limiter (plan-WP-09 step 4)', function (): void {
    $routes = Route::getRoutes()->getRoutes();
    $admin = array_filter($routes, fn (RoutingRoute $r): bool => str_starts_with($r->uri(), 'admin/') && ! str_starts_with($r->uri(), 'admin/sign-in'));

    expect(count($admin))->toBeGreaterThan(80)
        ->and(permsRouteAdminChainProblems($routes))->toBe([]);
});

it('fails a planted admin route without the idle limit or a limiter', function (): void {
    Route::middleware(['web', 'auth', 'device-session', 'surface:admin', 'can:foundation.roles.manage', 'throttle:api'])
        ->get('/admin/chain-planted-idle', fn () => 'x');
    Route::middleware(['web', 'auth', 'device-session', 'surface:admin', 'idle', 'can:foundation.roles.manage'])
        ->post('/admin/chain-planted-limit', fn () => 'x');

    $planted = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $r): bool => str_starts_with($r->uri(), 'admin/chain-planted'));

    expect(permsRouteAdminChainProblems($planted))->toEqualCanonicalizing([
        'GET|HEAD admin/chain-planted-idle: no idle',
        'POST admin/chain-planted-limit: no named limiter',
    ]);
});
