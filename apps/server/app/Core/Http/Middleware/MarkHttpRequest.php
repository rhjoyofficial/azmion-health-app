<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks the request as coming over HTTP (plan-WP-07 R23). SettingsService::asSystem() refuses to run while this mark
 * is present, so no route can ever change a setting as the system actor, whatever it calls. Registered globally
 * (every web and API request). The test runner is a console process, so runningInConsole() alone cannot tell.
 */
final class MarkHttpRequest
{
    public const string ATTRIBUTE = 'core.http_request';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::ATTRIBUTE, true);

        return $next($request);
    }

    public static function isMarked(Request $request): bool
    {
        return $request->attributes->get(self::ATTRIBUTE) === true;
    }
}
