<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Ui\UiPreferences;
use App\Modules\Foundation\Support\LostStep;
use Illuminate\Http\RedirectResponse;
use Inertia\ExceptionResponse;
use Inertia\Inertia;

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
            // Signed out already, and "Sign out" pressed on an old page: nothing is lost, so there is nothing to tell.
            if ($request->user() === null && ! LostStep::in($request)) {
                return back(303);
            }
            Inertia::flash('toast', ['type' => 'error', 'message' => __('feedback.error_page.419.message')]);

            // Without an error Inertia calls the 303 a success, and the page would say "saved". The key has no
            // words (kit/data/stale-write.ts): the notice says it, once.
            return back(303)->withErrors(['expired' => '']);
        }
        if (! in_array($status, self::STATUSES, true) || $request->hasHeader('X-Inertia-Partial-Data')) {
            return null;
        }

        return $error->render('error', ['status' => $status])->withSharedData();
    }
}
