<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Http\ProblemDetails;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `surface:<app|console|admin>` (plan-WP-07 decision 24): a signed-in account of another kind gets 403
 * `wrong_surface` (a patient account never lands in the console, a doctor never in the admin panel). One web session
 * holds one account; signing in elsewhere first signs out (GuestSurface).
 *
 * A person who opens the address gets the error page with words and the way home. A program, a part of a page and a write
 * keep the problem answer: the browser says that one itself (ErrorPages has the same rule for every other 403).
 */
final class EnsureSurface
{
    public function handle(Request $request, Closure $next, string $prefix): Response
    {
        $surface = Surface::fromPrefix($prefix) ?? throw new \LogicException("unknown surface {$prefix}");
        $user = $request->user();
        if (! $user instanceof User || ! $surface->accepts($user->account_kind)) {
            return self::isReader($request) && $user instanceof User
                ? self::page($request, Surface::webFor($user->account_kind))
                : ProblemDetails::response($request, 403, 'wrong_surface', (string) __('auth_errors.wrong_surface'));
        }

        return $next($request);
    }

    private static function isReader(Request $request): bool
    {
        return $request->isMethodSafe() && ! $request->expectsJson() && ! $request->hasHeader('X-Inertia-Partial-Data');
    }

    private static function page(Request $request, Surface $own): Response
    {
        return Inertia::render('error', ['status' => 403, 'wrongArea' => [
            'title' => __('auth_errors.wrong_area.title'),
            'message' => __('auth_errors.wrong_area.message'),
            'homeUrl' => '/'.$own->prefix(),
        ]])->toResponse($request)->setStatusCode(403);
    }
}
