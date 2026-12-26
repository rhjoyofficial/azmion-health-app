<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Http\SiteRequest;
use App\Core\Http\StaleWrite;
use App\Core\Ui\UiPreferences;
use App\Modules\Foundation\Support\LostStep;
use App\Modules\Web\Support\SiteProps;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\MalformedUrlException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * R15 (plan-WP-06): web errors render the kit's ErrorPage (pages/error.tsx) through Inertia, with
 * the shared props, so the page has the brand, the language and the theme of the user.
 *
 * - JSON (api/*, expectsJson) keeps Laravel's JSON; a local machine with debug on keeps the
 *   developer page.
 * - 419 (page expired): back to the page with a toast, never the Inertia error modal, and with an
 *   error, so that the page knows that its write was not done.
 * - A partial reload (a list asking only for its rows) keeps the plain status: the list shows the
 *   "no permission" block or its own error in place (kit/data/use-list.ts).
 * - A page of the public website (plan-WP-10 decisions 15 and 41) shows its own error page, website/error, with the
 *   website's menu, shared props and language; there 429 has a page too and every other 4xx is the common 404, also for
 *   a form sent to an address of the website, which no route takes. Any other request with the site mark (`/`, the
 *   feeds, a public picture) keeps the plain answer: it shows no page, and the page of the signed-in surfaces would ask
 *   who is reading.
 * - A write with the header KEEPS_PAGE keeps the plain status of a failure: its page holds words that
 *   are typed and not saved, and tells the failure itself (resources/js/lib/keeps-page.ts).
 */
final class ErrorPages
{
    /** Statuses with their own words on the page (lang/json/feedback, feedback.error_page.*). */
    public const STATUSES = [403, 404, 500, 503];

    /**
     * The same on a website page: a visitor over the rate limit reads a page too (plan-WP-10 decision 41), and every other
     * 4xx is a 404 (lead decision T8, see siteNotFound()).
     */
    public const SITE_STATUSES = [404, 429, 500, 503];

    /** The website's own 404 route (SiteNotFoundController). */
    private const string SITE_FALLBACK = 'site.fallback';

    /** What an error answer tells the browser about waiting; Inertia builds a new response and drops them. */
    private const array WAIT_HEADERS = ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];

    /** The same name as in resources/js/lib/keeps-page.ts. */
    public const KEEPS_PAGE = 'X-Dorodi-Keeps-Page';

    public static function handle(ExceptionResponse $error): ExceptionResponse|RedirectResponse|Response|null
    {
        $request = $error->request;
        $sitePage = SiteRequest::isPage($request);

        $notFound = self::siteNotFound($error, $sitePage);
        if ($notFound !== null) {
            return $notFound;
        }

        if ($request->is('api/*') || $request->expectsJson()) {
            return null;
        }
        if (app()->environment('local') && config('app.debug')) {
            return null;
        }

        if (! $sitePage && SiteRobotsHeader::isSiteRequest($request)) {
            return null;
        }

        $status = $error->statusCode();

        // A failure inside the web group (a real 419 from the token check, a 404 outside every
        // route) happens before SetLocale ran: resolve the language the same way here, from the
        // allow-listed locale cookie or the setting, never APP_LOCALE (verifier round 2, LOW 1). On a website
        // page the language of the address wins (SiteLocale put it on the request).
        app()->setLocale(UiPreferences::for($request)->locale());

        if ($status === 419) {
            // Signed out already, and "Sign out" pressed on an old page: nothing is lost, so there is nothing to tell.
            if ($request->user() === null && ! LostStep::in($request)) {
                return back(303);
            }
            Inertia::flash('toast', ['type' => 'error', 'message' => __('feedback.error_page.419.message')]);

            // Without an error Inertia calls the 303 a success, and the page would say "saved". The key has no
            // words (kit/data/stale-write.ts): the notice says it, once.
            return back(303)->withErrors(['expired' => '']);
        }
        if (! in_array($status, $sitePage ? self::SITE_STATUSES : self::STATUSES, true) || $request->hasHeader('X-Inertia-Partial-Data')) {
            return null;
        }

        if ($sitePage) {
            return self::sitePage($error, $status);
        }
        $isWrite = ! $request->isMethodSafe();
        if ($isWrite && $status >= 500 && $request->hasHeader(self::KEEPS_PAGE)) {
            return null;
        }

        return $error->render('error', ['status' => $status, 'lastPage' => $isWrite ? self::lastPage($request) : null])->withSharedData();
    }

    /**
     * The common 404 for every other "no" of the website, or null when this answer is not one (lead decision T8 of
     * plan-WP-10): "you may not", "gone" or "not this way" tells a stranger that something is there. It is made by the same
     * path as any other 404, so nothing in the answer differs (page, in-page visit, JSON).
     */
    private static function siteNotFound(ExceptionResponse $error, bool $sitePage): ?Response
    {
        $request = $error->request;
        $status = $error->statusCode();
        $refused = $status >= 400 && $status < 500 && ! in_array($status, [404, 429], true);

        if ($sitePage) {
            // Also a refusal the framework would answer with a redirect to the Referer (decision 9).
            $backToReferer = $error->exception instanceof ValidationException && $error->response->isRedirection();

            return $refused || $backToReferer ? app(ExceptionHandler::class)->render($request, new NotFoundHttpException) : null;
        }
        if (! $refused || $request->route() !== null) {
            return null;
        }

        // Refused before a route was found, so nothing of the website ran yet: no language, no robots header, no limiter.
        // The fallback route of the website makes the answer, with its whole middleware.
        if ($error->exception instanceof MethodNotAllowedHttpException && self::isPageAddress($request)) {
            return app(Router::class)->respondWithRoute(self::SITE_FALLBACK);
        }
        // Before the router even started: a crooked escape in the address, or a body over the size limit. The router gets
        // an unknown address of that language in its place.
        if (($error->exception instanceof MalformedUrlException || $error->exception instanceof PostTooLargeException)
            && preg_match('~\A/(bn|en)(?:/|\z)~', $request->getPathInfo(), $language) === 1) {
            $instead = $request->duplicate([], [], [], null, [], [
                ...$request->server->all(), 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => "/{$language[1]}/-", 'QUERY_STRING' => '',
            ]);
            // As the HTTP kernel does for the first one: the root view and the links ask for the current request.
            app()->instance('request', $instead);
            Facade::clearResolvedInstance('request');

            return app(Router::class)->dispatch($instead);
        }

        return null;
    }

    /** Would a GET of this address be answered by a page of the website, its 404 included? */
    private static function isPageAddress(Request $request): bool
    {
        $asked = $request->duplicate();
        $asked->setMethod('GET');
        try {
            $route = app(Router::class)->getRoutes()->match($asked);
        } catch (HttpExceptionInterface) {
            return false;
        }

        return in_array(SiteRequest::PAGES, $route->gatherMiddleware(), true);
    }

    private static function sitePage(ExceptionResponse $error, int $status): Response
    {
        $page = $error->render('website/error', self::sitePageProps($error->request, $status, mayRead: $status < 500))
            ->withSharedData()
            ->toResponse($error->request);

        // Also when SiteLocale refused, before the Inertia middleware that says it.
        $page->setVary('X-Inertia');

        foreach (self::WAIT_HEADERS as $name) {
            if ($error->response->headers->has($name)) {
                $page->headers->set($name, $error->response->headers->get($name));
            }
        }

        return $page;
    }

    /**
     * The props of `website/error` beside the shared ones (SiteErrorPageProps in types/site-pages.d.ts): the status, the
     * frame and the head. On a 500 or 503 ($mayRead false) they must be made without any read: the database may be the
     * thing that failed.
     *
     * @return array<string, mixed>
     */
    private static function sitePageProps(Request $request, int $status, bool $mayRead): array
    {
        return ['status' => $status, ...app(SiteProps::class)->error($request, $status, $mayRead)];
    }

    /** Where a write came from, as a path of ours. Its own address answers no GET: a reload there would be a bare 405. */
    private static function lastPage(Request $request): string
    {
        $path = (string) preg_replace('#^https?://[^/]+#i', '', StaleWrite::pageOfTheForm($request) ?? '');

        // "//host" would lead to another website.
        return preg_match('#^/(?!/)#', $path) !== 1 || $path === $request->getRequestUri() ? '/' : $path;
    }
}
