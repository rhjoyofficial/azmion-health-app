<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\IdleLimits;
use App\Modules\Foundation\Support\LostStep;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `idle` (plan-WP-07 decision 27, R28): the server decides the idle end, not the cookie. The last activity
 * lives in the session; past the limit (IdleLimits) the session ends (SignOut: `ended_at`, trust kept) and the browser
 * goes to its sign-in page with "signed out after a while". Activity is a navigation, a form POST or the keepalive
 * button; an Inertia prefetch (`Purpose: prefetch`), a poll (`X-Dorodi-Poll`) and an asset request do not count, nor does
 * the keepalive of a page that belongs to somebody else (isOfAnother).
 */
final class IdleTimeout
{
    public function __construct(
        private readonly IdleLimits $limits,
        private readonly SignOut $signOut,
        private readonly Clock $clock,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $surface = Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE));
        if (! $user instanceof User || $surface === null) {
            return $next($request);
        }

        $now = $this->clock->now()->getTimestamp();
        $last = $request->session()->get(SignInFlow::SESSION_LAST_ACTIVITY);
        $idleSeconds = $this->limits->minutes($user, $surface) * 60;
        if (! is_int($last) || $now - $last >= $idleSeconds) {
            $this->signOut->web($request, 'signed_out_idle', LostStep::in($request));

            return redirect('/'.$surface->prefix().'/sign-in');
        }

        if (self::counts($request) && ! self::isOfAnother($request, $user)) {
            $request->session()->put(SignInFlow::SESSION_LAST_ACTIVITY, $now);
        }

        return $next($request);
    }

    /**
     * A keepalive that names its person, and it is not the one who is signed in: somebody else has signed in in this browser since
     * the page was opened. Who types there keeps nobody's session alive. Only the keepalive names a person.
     */
    public static function isOfAnother(Request $request, User $user): bool
    {
        return $request->routeIs('session.keepalive') && $request->filled('user') && $request->input('user') !== $user->id;
    }

    /** R28: prefetches, polls and assets are not activity. */
    public static function counts(Request $request): bool
    {
        $purpose = strtolower((string) ($request->header('Purpose') ?? $request->header('Sec-Purpose') ?? ''));

        return ! str_contains($purpose, 'prefetch')
            && ! $request->headers->has('X-Dorodi-Poll')
            && ! $request->is('build/*', 'assets/*', 'favicon.ico');
    }
}
