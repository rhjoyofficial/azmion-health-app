<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Middleware;

use App\Modules\Booking\Support\BookingPermissions;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the one address of the API that a guest and a signed-in person share (POST /danger-checks). Without a token the request
 * goes on as a guest. With one it is asked everything that a signed-in address asks, so a token that was ended is refused and
 * never judged as if nobody had sent it.
 *
 * The contract puts it in front of the limiter in Laravel's order, so the limit counts the login and not the address that many
 * phones of a mobile network share.
 */
final class TokenOrGuest implements AuthenticatesRequests
{
    private const array SIGNED_IN = ['auth:sanctum', 'token-fresh', CheckForAnyAbility::class.':app:patient', 'consent-current', 'can:'.BookingPermissions::DANGER_CHECK];

    public function __construct(private readonly Router $router, private readonly Pipeline $pipeline) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->bearerToken() === null) {
            return $next($request);
        }

        return $this->pipeline->send($request)->through($this->router->resolveMiddleware(self::SIGNED_IN))->then($next);
    }
}
