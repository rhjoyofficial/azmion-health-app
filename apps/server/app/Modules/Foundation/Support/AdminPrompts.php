<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use Illuminate\Http\Request;

/**
 * The shared `stepUp` and `problem` props of the admin pages (lead change L-1). Only for a signed-in user whose web
 * session was opened on the admin surface: the step-up asks for the second step the user signs in with (authenticator
 * code, else PIN) and stays fresh for `sessions.step_up_minutes`; the problem is the one a failed step-up flashed.
 */
final readonly class AdminPrompts implements AdminSurfacePrompts
{
    public const string STEP_UP_URL = '/step-up';

    public function __construct(private SettingsService $settings) {}

    public function stepUp(Request $request): ?array
    {
        $user = $this->adminUser($request);

        return $user instanceof User ? $this->stepUpOf($user) : null;
    }

    public function stepUpOf(User $user): array
    {
        $method = UserTwoFactor::query()->where('user_id', $user->id)->value('method') === 'totp' ? 'totp' : 'pin';

        return ['url' => self::STEP_UP_URL, 'method' => $method, 'minutes' => $this->settings->int('sessions.step_up_minutes')];
    }

    public function problem(Request $request): ?array
    {
        if (! $this->adminUser($request) instanceof User) {
            return null;
        }
        $problem = AuthPages::problem($request);
        // Shown once: the next admin page no longer carries it.
        $request->session()->forget(AuthProblem::FLASH);

        return $problem;
    }

    private function adminUser(Request $request): ?User
    {
        $user = $request->user();
        if (! $user instanceof User || ! $request->hasSession()) {
            return null;
        }

        return Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE)) === Surface::Admin ? $user : null;
    }
}
