<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Http\ProblemDetails;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A refusal of a sign-in factor or security action, with its code from `lang/json/auth_errors` (plan-WP-07, spec/05
 * 1.4). The Actions throw it only AFTER the transaction that wrote any failure row has committed (R5), so the
 * failure count and the lock survive the error. The message is the code alone: never a PIN, code or phone.
 *
 * Over the API it renders as problem+json (status, code, `minutes` when a lock or wait has minutes left). On an
 * Inertia page it goes back (303) with the problem in the session flash `auth_problem` (shared as the `problem` page
 * prop, `AuthProblem` in types/auth-pages.d.ts), so the page's Alert or the step-up dialog can react.
 */
// An expected refusal answered to the caller (and counted in auth_events where it matters), never an error report.
final class AuthProblem extends RuntimeException implements ShouldntReport
{
    /** Session flash key holding `{code, minutes}` for the next Inertia page. */
    public const string FLASH = 'auth_problem';

    public function __construct(
        public readonly string $problem,
        public readonly int $status,
        public readonly ?int $minutes = null,
    ) {
        parent::__construct($problem);
    }

    public static function pinInvalid(): self
    {
        return new self('pin_invalid', 422);
    }

    public static function pinLocked(int $minutes): self
    {
        return new self('pin_locked', 423, $minutes);
    }

    /** Too many wrong tries in 24 hours: a patient resets the PIN by phone code; anyone else asks an admin (R1). */
    public static function resetRequired(string $accountKind): self
    {
        return $accountKind === 'patient' ? new self('pin_reset_required', 423) : self::askAdmin();
    }

    public static function askAdmin(): self
    {
        return new self('ask_admin', 423);
    }

    public static function pinFormat(): self
    {
        return new self(PinPolicy::FORMAT, 422);
    }

    public static function pinTooEasy(): self
    {
        return new self(PinPolicy::TOO_EASY, 422);
    }

    public static function pinMismatch(): self
    {
        return new self('pin_mismatch', 422);
    }

    public static function pinResetsExhausted(): self
    {
        return new self('pin_resets_exhausted', 429);
    }

    /** A TOTP user typed the PIN as the second step (R6). */
    public static function useAuthenticator(): self
    {
        return new self('use_authenticator', 422);
    }

    /** A PIN user sent an authenticator or recovery code (R6). */
    public static function usePin(): self
    {
        return new self('use_pin', 422);
    }

    public static function totpInvalid(): self
    {
        return new self('totp_invalid', 422);
    }

    public static function recoveryInvalid(): self
    {
        return new self('recovery_invalid', 422);
    }

    public static function twoStepRequiredByRole(): self
    {
        return new self('two_step_required_by_role', 403);
    }

    public static function stepUpRequired(): self
    {
        return new self('step_up_required', 403);
    }

    /** The device session is gone (revoked or ended) while the person acted on it. */
    public static function deviceRevoked(): self
    {
        return new self('token_revoked', 401);
    }

    public function render(Request $request): Response
    {
        if ($request->header('X-Inertia') !== null) {
            return $this->toInertia();
        }

        return ProblemDetails::response($request, $this->status, $this->problem, $this->title(),
            extensions: $this->minutes === null ? [] : ['minutes' => $this->minutes]);
    }

    /** Back to the page the person came from, with the problem for its Alert or the step-up dialog. */
    public function toInertia(): RedirectResponse
    {
        return redirect()->back(303)->with(self::FLASH, ['code' => $this->problem, 'minutes' => $this->minutes]);
    }

    private function title(): string
    {
        $minutes = $this->minutes ?? 0;
        // A day's wait reads "24 hours", not "1440 minutes"; problemText in kit/auth/code-step.tsx has the same rule.
        $inHours = $this->problem === 'cooloff_active' && $minutes > 120;
        $key = "auth_errors.{$this->problem}".($inHours ? '_hours' : '');
        $text = __($key);

        return strtr(is_string($text) && $text !== $key ? $text : $this->problem, [
            '{m}' => (string) ($this->minutes ?? ''),
            '{h}' => (string) intdiv($minutes + 59, 60),
        ]);
    }
}
