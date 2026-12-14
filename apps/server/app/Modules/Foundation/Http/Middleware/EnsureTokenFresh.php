<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use App\Core\Audit\AuditContext;
use App\Core\Http\ProblemDetails;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `token-fresh` (plan-WP-07 decision 28, R2, R8), right after `auth:sanctum` on every signed-in API route:
 * - only a real personal access token passes (a TransientToken, a browser cookie, never reaches an app route): 401
 *   `token_revoked`;
 * - its device session must exist, not revoked and not ended (every revoke path kills the token at once): 401
 *   `token_revoked`;
 * - the user must be active: 423 `account_locked`;
 * - not idle longer than `sessions.mobile_idle_days.<app>` since its last use, or since its creation when never used:
 *   401 `token_expired` (the token is deleted). No readable time, or no `expires_at`, is refused the same way (fails
 *   closed, security review finding 5). The longest life is the token's `expires_at` (`sessions.mobile_max_days`),
 *   which Sanctum refuses itself.
 * The last use is read as it was BEFORE this request (FoundationServiceProvider records it when Sanctum
 * authenticates the token, before Sanctum writes the new time).
 */
final class EnsureTokenFresh
{
    /** Request attribute holding the token's previous `last_used_at` (unix seconds or null). */
    public const string PREVIOUS_USE = 'dorodi.token_previous_use';

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly AuditContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        /** @var mixed $token */
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        if (! $user instanceof User || ! $token instanceof PersonalAccessToken) {
            return self::problem($request, 401, 'token_revoked');
        }

        $deviceSessionId = $token->getAttribute('device_session_id');
        $live = is_string($deviceSessionId) && DB::table('device_sessions')->where('id', $deviceSessionId)
            ->where('user_id', $user->id)->whereNull('revoked_at')->whereNull('ended_at')->exists();
        if (! $live) {
            return self::problem($request, 401, 'token_revoked');
        }
        if ($user->status !== 'active') {
            return self::problem($request, 423, 'account_locked');
        }

        $app = $token->can('app:doctor') ? 'doctor' : 'patient';
        $days = $this->settings->json('sessions.mobile_idle_days')[$app] ?? 1;
        $previous = $request->attributes->get(self::PREVIOUS_USE);
        $expires = $token->getAttribute('expires_at');
        // Fails closed (finding 5): no readable last use (or creation) time, or no expiry at all, is refused.
        if (! is_int($previous) || ! $expires instanceof CarbonInterface
            || $this->clock->now()->getTimestamp() - $previous >= (is_int($days) ? max(1, $days) : 1) * 86400) {
            $token->delete();

            return self::problem($request, 401, 'token_expired');
        }

        $this->context->setDeviceSessionId($deviceSessionId);

        return $next($request);
    }

    private static function problem(Request $request, int $status, string $code): Response
    {
        return ProblemDetails::response($request, $status, $code, (string) __("auth_errors.{$code}"));
    }
}
