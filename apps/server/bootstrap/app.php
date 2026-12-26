<?php

use App\Core\Http\ApiProblems;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Http\TrustedHosts;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SayWhatFailed;
use App\Http\Middleware\SetApiLocale;
use App\Http\Middleware\SetLocale;
use App\Modules\Foundation\Http\Middleware\SetActiveRole;
use App\Modules\Foundation\SignIn\KeptWish;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\View\Middleware\ShareErrorsFromSession;

// No exception keeps the arguments of its calls: a PIN or a phone number would stand in every error text (plan-WP-12, T11). Said here,
// where a request, artisan and every worker begin, so that a server with another php.ini is safe as well.
ini_set('zend.exception_ignore_args', '1');
ini_set('zend.exception_string_param_max_len', '0');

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

        // A guest is sent to the sign-in page of the surface asked for (plan-WP-07 decision 6, R5); the doctor they wanted is kept.
        $middleware->redirectGuestsTo(KeptWish::before(fn (Request $request): string => match (true) {
            $request->is('console', 'console/*') => '/console/sign-in',
            $request->is('admin', 'admin/*') => '/admin/sign-in',
            default => '/app/sign-in',
        }));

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

        // Which request a failure is about: the page of a write that was sent on cannot know it otherwise. Around everything that
        // can refuse; only the mark below, which refuses nothing, runs earlier.
        $middleware->prepend(SayWhatFailed::class);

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

        // The language is known before anything can refuse: Laravel puts the sign-in, the limits and the records of a route ahead of
        // every middleware that is not in its list, and the words of a used-up limit were in the default language of the server.
        $middleware->appendToPriorityList(after: ShareErrorsFromSession::class, append: SetLocale::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A refused web form flashes what was typed into the session. Never a second copy there of a NID, an address, a
        // phone number, a PIN, a code or a ticket (review RW8A-SEC, M4), nor a word about someone's health: every field of
        // the allergy and condition forms and the blood group (review RW8AF, F4), nor a name, a birth date or a text written about a
        // person: a correction, a note, an outcome, a reason (review RW8AF2, finding 4). Laravel adds its own three password fields.
        $exceptions->dontFlash([
            'nid', 'address', 'phone', 'code', 'pin', 'pin_confirmation', 'current_pin', 'old_code', 'new_code',
            'totp_code', 'recovery_code', 'ticket', 'trust_token',
            'substance', 'generic_name', 'reaction', 'severity', 'condition', 'onset_date', 'status', 'blood_group',
            'old_phone', 'details', 'note', 'outcome', 'reason', 'name', 'birth_date',
            // The form before a consult and the ticked danger signs (plan-WP-12, privacy reading L8).
            'answers', 'signs',
        ]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // spec/05 1.4 (N7): every framework error under /api/v1 answers problem+json; web pages keep their own answers.
        $exceptions->render(fn (Throwable $e, Request $request) => ApiProblems::render($e, $request));
    })->create();
