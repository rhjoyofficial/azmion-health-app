<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Http\AcceptLanguage;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\UiSettings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the language of an API request (spec/05 1.3, plan-WP-07 decision 42; verifier round 2, N6): what
 * `Accept-Language` asks for among the enabled languages (`lang.enabled`), else the patient-side default
 * (`lang.patient_default`, Bangla). Problem titles, validation messages, the consent texts and the SMS of a code
 * request without a `locale` field follow it. The page language cookie is never read here: an app sends the header.
 *
 * A global middleware, not one of the `api` group, and it does nothing outside /api: an address under /api/v1 that
 * matches no route, or the wrong method, never reaches a route group, and its 404 or 405 must speak the caller's
 * language too. Web pages keep SetLocale (the cookie, else the surface default).
 */
final class SetApiLocale
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*')) {
            app()->setLocale(self::localeOf($request));
        }

        return $next($request);
    }

    private static function localeOf(Request $request): string
    {
        $enabled = UiPreferences::for($request)->locales();
        $default = app(UiSettings::class)->oneOf('lang.patient_default', 'bn', UiPreferences::LOCALES);

        return AcceptLanguage::pick(
            $request->headers->get('Accept-Language'),
            $enabled,
            in_array($default, $enabled, true) ? $default : $enabled[0],
        );
    }
}
