<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use RuntimeException;

/**
 * A save came from a page that is no longer the latest: someone else changed the record in between. The ONE answer
 * to every stale save (plan-WP-09 decision 53, plan-WP-08 decision 8): one problem code, `stale_write`, and one
 * set of words in both languages. `ETag::check()` throws it; a place that compares another form of version (a
 * settings version number, a CMS `based_on_version`, a hash of a set) throws it too, or answers with
 * `StaleWrite::response($request)`.
 *
 * Laravel calls render():
 * - an API client that sent `If-Match`: 412 (spec/05 1.4);
 * - a save that sent the version as a field, and any other request: 409;
 * - an Inertia form: 409 with `X-Inertia-Redirect` to the page the form is on. The Inertia client then visits that
 *   page again, so the person sees the fresh values, with the words in `errors.stale_write` (for the form) and as
 *   an error toast. Nothing of what they typed is saved.
 *
 * Expected, not a fault: never reported to the error log.
 */
final class StaleWrite extends RuntimeException implements ShouldntReport
{
    public const string CODE = 'stale_write';

    /** The translation key of the words: "Someone else changed this. Reload and try again." */
    public const string WORDS = 'common.errors.stale_write';

    public function __construct()
    {
        parent::__construct(self::CODE);
    }

    public function render(Request $request): JsonResponse
    {
        return self::response($request);
    }

    public static function response(Request $request): JsonResponse
    {
        $words = (string) __(self::WORDS);
        $inertia = $request->hasHeader('X-Inertia') && ! $request->is('api/*');
        // The Inertia client follows X-Inertia-Redirect only on a 409.
        $status = ! $inertia && $request->headers->has('If-Match') ? 412 : 409;
        $response = ProblemDetails::response($request, $status, self::CODE, $words);

        $page = $inertia && $request->hasSession() ? self::pageOfTheForm($request) : null;
        if ($page !== null) {
            $request->session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag([self::CODE => [$words]])));
            Inertia::flash('toast', ['type' => 'error', 'message' => $words]);
            $response->headers->set('X-Inertia-Redirect', $page);
        }

        return $response;
    }

    /**
     * The page the form is on, from the Referer, when it is a page of this site. The Referer is the client's word:
     * anything that could lead elsewhere (another host, userinfo, a backslash, a control character) gives null, and
     * the answer is then the plain 409.
     */
    private static function pageOfTheForm(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        if (! is_string($referer) || preg_match('/[\\\\\x00-\x1F\x7F]/', $referer) === 1) {
            return null;
        }
        // A bare path ("/page", never "//host") cannot leave the site: read it on this host.
        if (preg_match('#^/(?!/)#', $referer) === 1) {
            return url($referer);
        }

        $origin = $request->getSchemeAndHttpHost();

        return str_starts_with($referer, $origin.'/') || $referer === $origin ? $referer : null;
    }
}
