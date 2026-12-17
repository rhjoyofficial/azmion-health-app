<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Ui\UiPreferences;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the language of the request (plan-WP-06 decision 17, R1, R14): the `locale` cookie, else the
 * surface default setting, among the enabled languages only. Runs before HandleInertiaRequests.
 */
final class SetLocale
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(UiPreferences::for($request)->locale());

        return $next($request);
    }
}
