<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Auth\Contracts\SurfaceLanding;
use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `landing` (plan-WP-11 decision 4, CR-11-24), on the three surface homes only, after the sign-in and consent
 * checks and before the permission check: an account a module has another first page for goes there. With no such module
 * the home answers as it always did.
 */
final class Landing
{
    public function __construct(private readonly Container $container) {}

    public function handle(Request $request, Closure $next): Response
    {
        $surface = (string) $request->segment(1);
        $user = $request->user();
        if (Surface::fromPrefix($surface) === null || ! $user instanceof User) {
            throw new LogicException('landing belongs on the home of a web surface, after the sign-in check');
        }

        foreach ($this->container->tagged(SurfaceLanding::TAG) as $landing) {
            $path = $landing instanceof SurfaceLanding ? $landing->landingFor($user, $surface) : null;
            if ($path === null) {
                continue;
            }
            // Only a page of this same surface: never another site, never the home itself (a loop).
            if (preg_match("#^/{$surface}(?:/[A-Za-z0-9_-]+)+$#D", $path) !== 1) {
                throw new LogicException("a landing of {$surface} must be a path below /{$surface}/");
            }
            // The message of the sign-in just finished is for the page the person sees, not for this step.
            $request->session()->reflash();

            return redirect($path);
        }

        return $next($request);
    }
}
