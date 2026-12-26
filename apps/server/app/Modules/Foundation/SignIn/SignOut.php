<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\LostStep;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Ends a session (plan-WP-07 decisions 22 and 27, R4, R20); with SignInFlow and StepUp the only class allowed to
 * invalidate a session (R10). Sign-out and idle end set `device_sessions.ended_at` and KEEP the trust (two-step off
 * still skips the PIN on this device next time); a revoked device (the middleware found `revoked_at`) is only logged
 * out here. The web session is invalidated, the CSRF token regenerated and the Inertia history cleared; an app token
 * is deleted.
 */
final class SignOut
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuthFactory $auth,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $notice  the notice for the next sign-in page (WebSignIn::NOTICE)
     * @param  bool  $isStepLost  this request wanted to change something and will not be done: the page says that instead
     */
    public function web(Request $request, string $notice = 'signed_out', bool $isStepLost = false): void
    {
        $deviceSessionId = $request->session()->get(SignInFlow::SESSION_DEVICE);
        $user = $this->auth->guard('web')->user();
        if (is_string($deviceSessionId) && $user instanceof User) {
            $this->end($user, $deviceSessionId, $notice === 'signed_out_idle' ? 'auth.idle_signed_out' : 'auth.signed_out');
        }

        $this->auth->guard('web')->logout();
        $request->session()->invalidate();
        // Only a session that ran out on the way to a doctor has a new wish; after "Sign out" there is none.
        KeptWish::note($request);
        $request->session()->regenerateToken();
        $request->session()->flash(WebSignIn::NOTICE, $isStepLost ? LostStep::NOTICE : $notice);
        Inertia::clearHistory();
    }

    /** POST /api/v1/auth/logout: the token is deleted, its device session ended (trust kept). */
    public function app(User $user, PersonalAccessToken $token): void
    {
        DB::transaction(function () use ($user, $token): void {
            $deviceSessionId = $token->getAttribute('device_session_id');
            $token->delete();
            if (is_string($deviceSessionId)) {
                $this->end($user, $deviceSessionId, 'auth.signed_out');
            }
        });
    }

    private function end(User $user, string $deviceSessionId, string $action): void
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $ended = DB::update('UPDATE device_sessions SET ended_at = ?, step_up_at = NULL, updated_at = ?
            WHERE id = ? AND user_id = ? AND ended_at IS NULL AND revoked_at IS NULL', [$now, $now, $deviceSessionId, $user->id]);
        if ($ended === 1) {
            $this->audit->audit($action, DeviceSession::query()->findOrFail($deviceSessionId));
        }
    }
}
