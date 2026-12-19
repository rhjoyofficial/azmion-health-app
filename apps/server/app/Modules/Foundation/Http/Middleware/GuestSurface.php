<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Models\User;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `guest-surface:<app|console|admin>` on the sign-in routes (plan-WP-07 decision 24, R24):
 * - a signed-in account this surface accepts is sent to the surface home;
 * - a signed-in account of another kind: a GET only shows the page (a guest GET never signs anyone out, so a forged
 *   link cannot log a person out); the code POST signs the current account out first, with a notice on the next page.
 */
final class GuestSurface
{
    public function __construct(private readonly SignOut $signOut) {}

    public function handle(Request $request, Closure $next, string $prefix): Response
    {
        $surface = Surface::fromPrefix($prefix) ?? throw new \LogicException("unknown surface {$prefix}");
        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }
        if ($surface->accepts($user->account_kind)) {
            return redirect('/'.$prefix);
        }
        if ($request->isMethod('POST') && $request->routeIs('*.sign-in.code')) {
            $this->signOut->web($request, 'signed_out_other_surface');
        }

        return $next($request);
    }
}
