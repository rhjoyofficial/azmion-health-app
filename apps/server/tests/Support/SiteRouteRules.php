<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\Middleware\CanAny;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Modules\Accounts\Http\Middleware\EnsureConsentCurrent;
use App\Modules\Admin\Http\Middleware\SettingStepUp;
use App\Modules\Foundation\Http\Middleware\EnsureDeviceSessionActive;
use App\Modules\Foundation\Http\Middleware\EnsureSurface;
use App\Modules\Foundation\Http\Middleware\EnsureTokenFresh;
use App\Modules\Foundation\Http\Middleware\GuestSurface;
use App\Modules\Foundation\Http\Middleware\IdleTimeout;
use App\Modules\Foundation\Http\Middleware\RequireFreshStepUp;
use App\Modules\Foundation\Http\Middleware\SetActiveRole;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\AuthenticateWithBasicAuth;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/**
 * Where App\Core\Http\Middleware\SiteRobotsHeader may stand (plan review R2-16 of WP-10): it marks a request as an
 * anonymous website request, and code behind the mark never asks who is reading. On a route that starts a session or
 * asks for a user that would be a lie, so no route may carry both.
 */
final class SiteRouteRules
{
    /** Middleware that starts a session, reads the user or asks for a right; a subclass counts too. */
    public const array SIGNED_IN = [
        StartSession::class, AuthenticateSession::class, EnsureFrontendRequestsAreStateful::class,
        Authenticate::class, AuthenticateWithBasicAuth::class, Authorize::class, RequirePassword::class,
        CheckAbilities::class, CheckForAnyAbility::class, CanAny::class,
        EnsureDeviceSessionActive::class, EnsureSurface::class, GuestSurface::class, IdleTimeout::class, SetActiveRole::class,
        EnsureTokenFresh::class, EnsureConsentCurrent::class, RequireFreshStepUp::class, SettingStepUp::class,
    ];

    /**
     * The routes that carry SiteRobotsHeader together with one of SIGNED_IN. Groups and aliases are resolved as the
     * router resolves them for a real request, so `web`, `auth:sanctum` or `can:x` are seen for what they are.
     *
     * @param  iterable<Route>  $routes
     * @return list<string> "METHOD uri: Class, Class"
     */
    public static function signedInSiteRoutes(iterable $routes): array
    {
        $router = app(Router::class);
        $problems = [];
        foreach ($routes as $route) {
            $classes = array_map(
                fn (string $middleware): string => explode(':', $middleware, 2)[0],
                array_filter($router->gatherRouteMiddleware($route), is_string(...)),
            );
            if (! self::holds($classes, SiteRobotsHeader::class)) {
                continue;
            }
            $found = array_filter(self::SIGNED_IN, fn (string $signedIn): bool => self::holds($classes, $signedIn));
            if ($found !== []) {
                $problems[] = $route->methods()[0].' '.$route->uri().': '.implode(', ', array_map(class_basename(...), $found));
            }
        }

        return $problems;
    }

    /** @param  array<string>  $classes */
    private static function holds(array $classes, string $wanted): bool
    {
        foreach ($classes as $class) {
            if (is_a($class, $wanted, true)) {
                return true;
            }
        }

        return false;
    }
}
