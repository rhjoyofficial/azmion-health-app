<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\SessionTimeouts;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The web idle limits (plan-WP-07 decision 27): the staff surfaces (console, admin) use the SMALLEST
 * `sessions.staff_idle_minutes` over the user's active roles (scope role, then global); the patient web
 * `sessions.patient_web_idle_minutes`. The server rule (IdleTimeout) and the dialog (`sessionTimeout` page prop) read
 * the same number. The dialog warns 2 minutes before the end, a UI constant.
 */
final class IdleLimits implements SessionTimeouts
{
    public const int WARN_BEFORE_SECONDS = 120;

    public function __construct(private readonly SettingsService $settings) {}

    public function minutes(User $user, Surface $surface): int
    {
        if ($surface->isPatientSide()) {
            return $this->settings->int('sessions.patient_web_idle_minutes');
        }

        /** @var list<string> $roleIds */
        $roleIds = DB::table('user_roles')->where('user_id', $user->id)->whereNull('revoked_at')
            ->distinct()->pluck('role_id')->map(fn (mixed $id): string => (string) $id)->all();
        $limits = array_map(fn (string $roleId): int => $this->settings->int('sessions.staff_idle_minutes', SettingScope::role($roleId)), $roleIds);

        return $limits === [] ? $this->settings->int('sessions.staff_idle_minutes') : min($limits);
    }

    /** Seconds until IdleTimeout ends this session, when nothing more happens; 0 without a session that counts. */
    public function secondsLeft(Request $request, int $now): int
    {
        $user = $request->user();
        $surface = Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE));
        $last = $request->session()->get(SignInFlow::SESSION_LAST_ACTIVITY);
        if (! $user instanceof User || $surface === null || ! is_int($last)) {
            return 0;
        }

        return max(0, $last + $this->minutes($user, $surface) * 60 - $now);
    }

    public function for(Request $request): ?array
    {
        $user = $request->user();
        $surface = $request->hasSession() ? Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE)) : null;
        if (! $user instanceof User || $surface === null) {
            return null;
        }

        return [
            'idleMinutes' => $this->minutes($user, $surface),
            'warnBeforeSeconds' => self::WARN_BEFORE_SECONDS,
            'keepaliveUrl' => '/session/keepalive',
            'signOutUrl' => '/sign-out',
        ];
    }
}
