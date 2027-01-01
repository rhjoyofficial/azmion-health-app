<?php

use App\Core\Http\ApiProblems;
use App\Core\Http\Middleware\DevicePolicy;
use App\Core\Http\Middleware\MarkHttpRequest;
use App\Core\Http\Middleware\PageHeaders;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Http\SiteRequest;
use App\Core\Http\TrustedHosts;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SayWhatFailed;
use App\Http\Middleware\SetApiLocale;
use App\Http\Middleware\SetLocale;
use App\Modules\Foundation\Http\Middleware\SetActiveRole;
use App\Modules\Foundation\SignIn\KeptWish;
use App\Modules\Foundation\Support\LostStep;
use App\Modules\Vault\Support\UploadTooLarge;
use App\Modules\Web\Http\Middleware\HandleSiteRequests;
use App\Modules\Web\Http\Middleware\SiteLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\PostTooLargeException;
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
        health: '/up',
    )
    // Who opens a live line is asked like every page: signed in, on a device that is still signed in, and with a consent of now.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth', 'device-session', 'consent-current', 'throttle:api']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Read by the server before any page renders and allow-listed there (plan-WP-06 R23); none holds a secret.
        $middleware->encryptCookies(except: ['appearance', 'locale', 'dorodi_sidebar', 'dorodi_large_text', 'dorodi_low_data']);

        // A guest is sent to the sign-in page of the surface asked for (plan-WP-07 decision 6, R5), and is told there when a step
        // was lost; the doctor they wanted is kept.
        $middleware->redirectGuestsTo(KeptWish::before(LostStep::guestsTo(...)));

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

        // What a browser may do with an answer (plan-WP-25 decision 24): around everything that answers, a refusal and a failure too.
        $middleware->prepend(PageHeaders::class);

        // R23: marks every HTTP request, so SettingsService::asSystem() (console only) is refused inside one.
        $middleware->prepend(MarkHttpRequest::class);

        $middleware->web(append: [
            HandleAppearance::class,
            SetLocale::class,
            // Decision 34: the active staff role (AD-03), before the shared props read it.
            SetActiveRole::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            DevicePolicy::class,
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
            // The fields of a paper in the vault, and a search word, which can name an illness (props reviews 18a: L5, N2).
            'title', 'occurred_on', 'kind', 'search',
            // The measured numbers, and the report they stand in (privacy reading 18b, L1).
            'values', 'vault_item_id',
            // The form before a consult and the ticked danger signs (plan-WP-12, privacy reading L8).
            'answers', 'signs',
            // What people write to support, and what is written about it (plan-WP-15, 15b).
            'body', 'question', 'answer',
            // Where the earnings of a doctor go (plan-WP-13 decision 39).
            'holder', 'provider', 'branch', 'number',
            // The bank account that money of a wallet goes to (plan-WP-13 decision 29): the name, the bank, the branch and the number.
            'account',
        ]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // plan-WP-18 decision 13 (e): a page or a PDF above PHP's own limit has the words of the upload. Before the line below,
        // which answers every other address.
        $exceptions->render(fn (PostTooLargeException $e, Request $request) => UploadTooLarge::render($e, $request));

        // spec/05 1.4 (N7): every framework error under /api/v1 answers problem+json; web pages keep their own answers.
        $exceptions->render(fn (Throwable $e, Request $request) => ApiProblems::render($e, $request));
    })->create();
