<?php

use App\Core\Http\ApiProblems;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Http\SiteRequest;
use App\Core\Http\TrustedHosts;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetApiLocale;
use App\Http\Middleware\SetLocale;
use App\Modules\Foundation\Http\Middleware\SetActiveRole;
use App\Modules\Web\Http\Middleware\HandleSiteRequests;
use App\Modules\Web\Http\Middleware\SiteLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Read by the server before any page renders and allow-listed there (plan-WP-06 R23); none holds a secret.
        $middleware->encryptCookies(except: ['appearance', 'locale', 'dorodi_sidebar', 'dorodi_large_text', 'dorodi_low_data']);

        // A guest is sent to the sign-in page of the surface asked for (plan-WP-07 decision 6, R5).
        $middleware->redirectGuestsTo(fn (Request $request): string => match (true) {
            $request->is('console', 'console/*') => '/console/sign-in',
            $request->is('admin', 'admin/*') => '/admin/sign-in',
            default => '/app/sign-in',
        });

        // R18: forwarded headers only from the proxies in config('trustedproxy.proxies') (TRUSTED_PROXIES; empty = none,
        // fail closed), read by the framework's TrustProxies at each request. Only For, Proto and Host are believed.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_HOST);

        // B-N2H: outside a developer PC and the tests the server answers only for the host of APP_URL and the hosts of
        // TRUSTED_HOSTS, each as an exact name (no subdomains). Any other Host header is refused (400) wherever the
        // address of the call is read, so no redirect, page address or link is built from a name the caller chose.
        // Read at each request (a closure), so the config cache and the tests see the current values.
        $middleware->trustHosts(at: fn (): array => TrustedHosts::patterns(), subdomains: false);

        // Decision 42 (N6): an /api/v1 answer speaks the language of Accept-Language. Global, ahead of the framework's own
        // middleware, so a 404 outside every route, a 413 or a 503 does too. It stays above the R23 line: a later
        // prepend() runs earlier, so the mark below is still the first thing every request meets.
        $middleware->prepend(SetApiLocale::class);

        // R23: marks every HTTP request, so SettingsService::asSystem() (console only) is refused inside one.
        $middleware->prepend(MarkHttpRequest::class);

        $middleware->web(append: [
            HandleAppearance::class,
            SetLocale::class,
            // Decision 34: the active staff role (AD-03), before the shared props read it.
            SetActiveRole::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // The public website (plan-WP-10 decision 5): no session, no cookie read or set beyond the plain preference
        // cookies, nobody asked who is reading. The order matters: the robots header is outermost, so a 404, a 429 and an
        // error page carry it too; the limiter is last, so its 429 page already has the language and the shared props.
        $middleware->group(SiteRequest::PAGES, [
            SiteRobotsHeader::class,
            'cache.headers:private;no_cache;etag',
            SiteLocale::class,
            HandleAppearance::class,
            HandleSiteRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            'throttle:site',
        ]);
        $middleware->group(SiteRequest::FEEDS, [SiteRobotsHeader::class, 'throttle:site']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // spec/05 1.4 (N7): every framework error under /api/v1 answers problem+json; web pages keep their own answers.
        $exceptions->render(fn (Throwable $e, Request $request) => ApiProblems::render($e, $request));
    })->create();
