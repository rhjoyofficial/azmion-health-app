<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Http\SiteRequest;
use App\Core\Ui\UiPreferences;
use App\Modules\Web\Support\SiteProps;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * R15 (plan-WP-06): web errors render the kit's ErrorPage (pages/error.tsx) through Inertia, with
 * the shared props, so the page has the brand, the language and the theme of the user.
 *
 * - JSON (api/*, expectsJson) keeps Laravel's JSON; a local machine with debug on keeps the
 *   developer page.
 * - 419 (page expired): back to the page with a toast, never the Inertia error modal.
 * - A partial reload (a list asking only for its rows) keeps the plain status: the list shows the
 *   "no permission" block or its own error in place (kit/data/use-list.ts).
 * - A page of the public website (plan-WP-10 decisions 15 and 41) shows its own error page, website/error, with the
 *   website's menu, shared props and language; there 429 has a page too and a 403 is the common 404. Any other request
 *   with the site mark (`/`, the feeds, a public picture) keeps the plain answer: it shows no page, and the page of the
 *   signed-in surfaces would ask who is reading.
 */
final class ErrorPages
{
    /** Statuses with their own words on the page (lang/json/feedback, feedback.error_page.*). */
    public const STATUSES = [403, 404, 500, 503];

    /**
     * The same on a website page: a visitor over the rate limit reads a page too (plan-WP-10 decision 41), and there is
     * no 403 (lead decision T8, see handle()).
     */
    public const SITE_STATUSES = [404, 429, 500, 503];

    /** What an error answer tells the browser about waiting; Inertia builds a new response and drops them. */
    private const array WAIT_HEADERS = ['Retry-After', 'X-RateLimit-Limit', 'X-RateLimit-Remaining', 'X-RateLimit-Reset'];

    public static function handle(ExceptionResponse $error): ExceptionResponse|RedirectResponse|Response|null
    {
        $request = $error->request;
        $sitePage = SiteRequest::isPage($request);

        // Lead decision T8 of plan-WP-10: "you may not see this" tells a stranger that it exists. On the website it is the
        // common 404, made by the same path as any other, so nothing in the answer differs (page, in-page visit, JSON).
        // The same for a refusal the framework would answer with a redirect to the Referer (decision 9).
        $backToReferer = $error->statusCode() === 419 || ($error->exception instanceof ValidationException && $error->response->isRedirection());
        if ($sitePage && ($error->statusCode() === 403 || $backToReferer)) {
            return app(ExceptionHandler::class)->render($request, new NotFoundHttpException);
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
            Inertia::flash('toast', ['type' => 'error', 'message' => __('feedback.error_page.419.message')]);

            return back(303);
        }
        if (! in_array($status, $sitePage ? self::SITE_STATUSES : self::STATUSES, true) || $request->hasHeader('X-Inertia-Partial-Data')) {
            return null;
        }

        return $sitePage
            ? self::sitePage($error, $status)
            : $error->render('error', ['status' => $status])->withSharedData();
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
}
