<?php

declare(strict_types=1);

namespace App\Http\Errors;

use App\Core\Http\RateLimits;
use App\Core\Http\StaleWrite;
use App\Core\Ui\RequestLocale;
use App\Core\Ui\SharedUiProps;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\ExceptionResponse;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * R15 (plan-WP-06): web errors render the kit's ErrorPage (pages/error.tsx) through Inertia, with
 * the shared props, so the page has the brand, the language and the theme of the user.
 *
 * - JSON (api/*, expectsJson) keeps Laravel's JSON; a local machine with debug on keeps the
 *   developer page.
 * - A limit without a name of ours: problem+json with our words, as RateLimits says every limit; the browser shows it as a toast.
 * - 419 (page expired): back to the page with a toast, never the Inertia error modal, and with an
 *   error, so that the page knows that its write was not done.
 * - A partial reload (a list asking only for its rows) keeps the plain status: the list shows the
 *   "no permission" block or its own error in place (kit/data/use-list.ts).
 * - A failed write of Inertia keeps the plain status, always: a page is a success for Inertia, so the
 *   page said "Saved" about nothing and what was typed was gone. The browser says it in words
 *   (resources/js/hooks/use-failed-answer-toast.ts). FailedWritesTest walks every write route.
 * - Any other status of the framework (405, 413), opened without Inertia: PlainErrorPage, not its English words.
 * - The page comes whatever is broken: without the database, the cache and the session it is made from
 *   the request alone, and when that fails too, PlainErrorPage comes. ErrorPageAloneTest.
 */
final class ErrorPages
{
    /** Statuses with their own words on the page (lang/json/feedback, feedback.error_page.*). */
    public const STATUSES = [403, 404, 500, 503];

    public static function handle(ExceptionResponse $error): ?Response
    {
        $request = $error->request;

        if ($request->is('api/*')) {
            return null;
        }
        // A limit without a name of ours (`throttle:30,1`) says it like all the others. Any other 429 brought its own answer.
        if ($error->exception instanceof ThrottleRequestsException) {
            return RateLimits::tooMany($request, $error->exception->getHeaders());
        }
        if ($request->expectsJson()) {
            return null;
        }
        if (app()->environment('local') && config('app.debug')) {
            return null;
        }

        $status = $error->statusCode();

        // A failure of the token check (a real 419) or a 404 outside every route happens before SetLocale ran: the same language
        // here, never APP_LOCALE (verifier round 2, LOW 1).
        $isUsual = RequestLocale::set($request);

        if ($status === 419) {
            return self::expired();
        }

        $isWrite = ! $request->isMethodSafe();
        if (! in_array($status, self::STATUSES, true)) {
            return self::isBare($error) ? self::plain($error) : null;
        }
        if ($request->hasHeader('X-Inertia-Partial-Data')
            || ($isWrite && $request->hasHeader('X-Inertia'))) {
            return null;
        }

        return self::page($error, $isWrite ? self::lastPage($request) : null, $isUsual);
    }

    /** The framework's own page, in English: nobody brought an answer, and no script of ours is there to say it in words. */
    private static function isBare(ExceptionResponse $error): bool
    {
        return $error->statusCode() >= 400
            && $error->exception instanceof HttpExceptionInterface
            && ! $error->request->hasHeader('X-Inertia');
    }

    private static function plain(ExceptionResponse $error): Response
    {
        $request = $error->request;
        $status = $error->statusCode();
        // An address that takes only a form has nothing to open again.
        $page = $status === 405 || ! $request->isMethodSafe() ? self::lastPage($request) : null;
        $answer = PlainErrorPage::response($status, $request, $page);
        if ($error->exception instanceof HttpExceptionInterface) {
            $answer->headers->add($error->exception->getHeaders());
        }

        return $answer;
    }

    private static function expired(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => __('feedback.error_page.419.message')]);

        // Without an error Inertia calls the 303 a success, and the page would say "saved". The key has no
        // words (kit/data/stale-write.ts): the notice says it, once.
        return back(303)->withErrors(['expired' => '']);
    }

    /** Built here and not later: whatever fails while it is built, the next one comes. */
    private static function page(ExceptionResponse $error, ?string $lastPage, bool $isUsual): Response
    {
        $request = $error->request;
        $page = null;
        $error->render('error', ['status' => $error->statusCode(), 'lastPage' => $lastPage]);
        $usual = function () use ($error, $request, &$page): void {
            $page = (clone $error)->withSharedData()->toResponse($request);
        };
        $alone = function () use ($error, $request, &$page): void {
            Inertia::flushShared();
            Inertia::share(SharedUiProps::fromRequestAlone($request));
            $page = $error->toResponse($request);
        };

        if (($isUsual && self::tries($usual)) || self::tries($alone)) {
            return $page;
        }

        return PlainErrorPage::response($error->statusCode(), $request, $lastPage);
    }

    /** False when it failed. The cause of the answer itself is in the log already; this says why its page is a simpler one. */
    private static function tries(Closure $step): bool
    {
        try {
            $step();

            return true;
        } catch (Throwable $thrown) {
            Log::warning('ui: the usual error page could not be made, a simpler one is sent', ['exception' => $thrown]);

            return false;
        }
    }

    /** Where a write came from, as a path of ours. Its own address answers no GET: a reload there would be a bare 405. */
    private static function lastPage(Request $request): string
    {
        $path = (string) preg_replace('#^https?://[^/]+#i', '', StaleWrite::pageOfTheForm($request) ?? '');

        // "//host" would lead to another website.
        return preg_match('#^/(?!/)#', $path) !== 1 || $path === $request->getRequestUri() ? '/' : $path;
    }
}
