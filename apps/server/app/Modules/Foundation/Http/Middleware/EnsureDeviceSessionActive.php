<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Audit\AuditContext;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\LostStep;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `device-session` (plan-WP-07 decision 22, R2, R4), after `auth` on every signed-in web route: the browser's
 * device session is read by primary key on EVERY request (no cache, one indexed read). Missing, another user's,
 * revoked, ended, or a user that is no longer active: the session ends here (SignOut) and the browser goes to its
 * sign-in page with "You were signed out". Otherwise the device session becomes the AuditContext's, and
 * `last_seen_at` / `ip_last` are written at most every 5 minutes.
 */
final class EnsureDeviceSessionActive
{
    /** `last_seen_at` is refreshed at most this often (decision 22). */
    public const int SEEN_EVERY_SECONDS = 300;

    public function __construct(
        private readonly SignOut $signOut,
        private readonly AuditContext $context,
        private readonly Clock $clock,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $id = $request->hasSession() ? $request->session()->get(SignInFlow::SESSION_DEVICE) : null;
        $kind = $user instanceof User ? $user->account_kind : 'patient';
        // The account status is read with the row (one query), never from the user object the guard may hold.
        $row = $user instanceof User && is_string($id)
            ? DB::table('device_sessions')->join('users', 'users.id', '=', 'device_sessions.user_id')
                ->where('device_sessions.id', $id)->where('device_sessions.user_id', $user->id)
                ->first(['device_sessions.revoked_at', 'device_sessions.ended_at', 'device_sessions.last_seen_at', 'users.status'])
            : null;

        if (! is_object($row) || $row->revoked_at !== null || $row->ended_at !== null || $row->status !== 'active') {
            $surface = Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE)) ?? Surface::webFor($kind);
            $this->signOut->web($request, 'signed_out', LostStep::in($request));

            return redirect('/'.$surface->prefix().'/sign-in');
        }

        $this->context->setDeviceSessionId((string) $id);
        $now = $this->clock->now();
        if ($now->getTimestamp() - CarbonImmutable::parse((string) $row->last_seen_at)->getTimestamp() >= self::SEEN_EVERY_SECONDS) {
            DB::update('UPDATE device_sessions SET last_seen_at = ?, ip_last = ?::inet, updated_at = ? WHERE id = ?',
                [$now->format('Y-m-d H:i:s.uP'), $request->ip(), $now->format('Y-m-d H:i:s.uP'), $id]);
        }

        return $next($request);
    }
}
