<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Http\ProblemDetails;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `surface:<app|console|admin>` (plan-WP-07 decision 24): a signed-in account of another kind gets 403
 * `wrong_surface` (a patient account never lands in the console, a doctor never in the admin panel). One web session
 * holds one account; signing in elsewhere first signs out (GuestSurface).
 */
final class EnsureSurface
{
    public function handle(Request $request, Closure $next, string $prefix): Response
    {
        $surface = Surface::fromPrefix($prefix) ?? throw new \LogicException("unknown surface {$prefix}");
        $user = $request->user();
        if (! $user instanceof User || ! $surface->accepts($user->account_kind)) {
            return ProblemDetails::response($request, 403, 'wrong_surface', (string) __('auth_errors.wrong_surface'));
        }

        return $next($request);
    }
}
