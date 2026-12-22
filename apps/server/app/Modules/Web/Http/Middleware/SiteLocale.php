<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Middleware;

use App\Core\Ui\UiPreferences;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of a website page is the first part of its address (plan-WP-10 decision 4), never the cookie: a shared
 * link opens in the language it was shared in, and one address has one body for a cache. Puts it on the request for
 * UiPreferences, which every later reader asks. A language that is switched off (`lang.enabled`) is a 404.
 *
 * Under the wide fallback the first part may be anything: an enabled language there still decides the language of the
 * 404 page; else the ordinary rule does (cookie, then lang.patient_default).
 */
final class SiteLocale
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $preferences = UiPreferences::for($request);
        $named = $request->route()?->parameter('locale');
        $language = is_string($named) ? $named : $request->segment(1);
        $enabled = in_array($language, $preferences->locales(), true);

        if ($enabled) {
            $request->attributes->set(UiPreferences::ADDRESS_LOCALE, $language);
        }
        app()->setLocale($preferences->locale());

        if (is_string($named) && ! $enabled) {
            abort(404);
        }

        return $next($request);
    }
}
