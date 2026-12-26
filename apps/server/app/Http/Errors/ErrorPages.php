<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Http\StaleWrite;
use App\Core\Ui\UiPreferences;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\ExceptionResponse;
use Inertia\Inertia;

/**
 * R15 (plan-WP-06): web errors render the kit's ErrorPage (pages/error.tsx) through Inertia, with
 * the shared props, so the page has the brand, the language and the theme of the user.
 *
 * - JSON (api/*, expectsJson) keeps Laravel's JSON; a local machine with debug on keeps the
 *   developer page.
 * - 419 (page expired): back to the page with a toast, never the Inertia error modal.
 * - A partial reload (a list asking only for its rows) keeps the plain status: the list shows the
 *   "no permission" block or its own error in place (kit/data/use-list.ts).
 * - A failed write of Inertia keeps the plain status, always: a page is a success for Inertia, so the
 *   page said "Saved" about nothing and what was typed was gone. The browser says it in words
 *   (resources/js/hooks/use-failed-answer-toast.ts). FailedWritesTest walks every write route.
 */
final class ErrorPages
{
    /** Statuses with their own words on the page (lang/json/feedback, feedback.error_page.*). */
    public const STATUSES = [403, 404, 500, 503];

    public static function handle(ExceptionResponse $error): ExceptionResponse|RedirectResponse|null
    {
        $request = $error->request;

        if ($request->is('api/*') || $request->expectsJson()) {
            return null;
        }
        if (app()->environment('local') && config('app.debug')) {
            return null;
        }

        $status = $error->statusCode();

        // A failure inside the web group (a real 419 from the token check, a 404 outside every
        // route) happens before SetLocale ran: resolve the language the same way here, from the
        // allow-listed locale cookie or the setting, never APP_LOCALE (verifier round 2, LOW 1).
        app()->setLocale(UiPreferences::for($request)->locale());

        if ($status === 419) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('feedback.error_page.419.message')]);

            return back(303);
        }
        if (! in_array($status, self::STATUSES, true) || $request->hasHeader('X-Inertia-Partial-Data')) {
            return null;
        }

        $isWrite = ! $request->isMethodSafe();
        if ($isWrite && $request->hasHeader('X-Inertia')) {
            return null;
        }

        return $error->render('error', ['status' => $status, 'lastPage' => $isWrite ? self::lastPage($request) : null])->withSharedData();
    }

    /** Where a write came from, as a path of ours. Its own address answers no GET: a reload there would be a bare 405. */
    private static function lastPage(Request $request): string
    {
        $path = (string) preg_replace('#^https?://[^/]+#i', '', StaleWrite::pageOfTheForm($request) ?? '');

        // "//host" would lead to another website.
        return preg_match('#^/(?!/)#', $path) !== 1 || $path === $request->getRequestUri() ? '/' : $path;
    }
}
