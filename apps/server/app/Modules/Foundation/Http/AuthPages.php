<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http;

use App\Core\Http\RateLimits;
use App\Core\Notify\Pot;
use App\Core\Notify\Pots;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Ui\UiPreferences;
use App\Http\Dev\DevMessageRoutes;
use App\Modules\Foundation\SignIn\KeptWish;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInResult;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Shared pieces of the WP-07 web pages (types/auth-pages.d.ts): the `problem` prop from the `auth_problem` flash, the
 * dev message log link, the masked phone, the step redirects of the sign-in, and the finish of a web sign-in (login on
 * a regenerated session id, the trust cookie of the account kind). Every page is rendered with encrypted history; the
 * `auth-page` middleware adds `Cache-Control: no-store` (R20).
 */
final class AuthPages
{
    /** 400 days (decision 21). */
    public const int TRUST_COOKIE_MINUTES = 400 * 24 * 60;

    /** @param array<string, mixed> $props */
    public static function render(string $component, array $props): Response
    {
        Inertia::encryptHistory();

        return Inertia::render($component, $props);
    }

    /** @return array{code: string, minutes: int|null, triesLeft: int|null}|null */
    public static function problem(Request $request): ?array
    {
        $flash = $request->session()->get(AuthProblem::FLASH);
        if (! is_array($flash) || ! is_string($flash['code'] ?? null)) {
            return null;
        }

        return [
            'code' => $flash['code'],
            'minutes' => is_int($flash['minutes'] ?? null) ? $flash['minutes'] : null,
            'triesLeft' => is_int($flash['triesLeft'] ?? null) ? $flash['triesLeft'] : null,
        ];
    }

    public static function devMessagesUrl(): ?string
    {
        return DevMessageRoutes::enabled() ? '/dev/messages' : null;
    }

    public static function maskedPhone(Request $request): ?string
    {
        $phone = $request->session()->get(WebSignIn::PHONE);

        return is_string($phone) ? BdPhone::mask($phone) : null;
    }

    public static function resendAfterSeconds(Request $request): int
    {
        $at = $request->session()->get(WebSignIn::RESEND_AT);

        return is_int($at) ? max(0, $at - app(Clock::class)->now()->getTimestamp()) : 0;
    }

    /**
     * The pots of the patient codes are nearly empty: every code page then says the same sentence to every number (plan-WP-15
     * decision 6). Said only to some, it would show whose number has a login.
     */
    public static function manyAskForCodes(): bool
    {
        $pots = app(Pots::class);

        return $pots->isNearlyFull(Pot::CodeKnown) || $pots->isNearlyFull(Pot::CodeNew);
    }

    public static function codeValidMinutes(): int
    {
        return app(SettingsService::class)->int('otp.valid_minutes');
    }

    /** The page folder of a web surface: `patient`, `console`, `admin`. */
    public static function folder(Surface $surface): string
    {
        return $surface === Surface::PatientWeb ? 'patient' : (string) $surface->prefix();
    }

    public static function base(Surface $surface): string
    {
        return '/'.$surface->prefix();
    }

    /** The page a sign-in step lives on. */
    public static function stepUrl(Surface $surface, SignInStep $step): string
    {
        $base = self::base($surface);

        return match ($step) {
            SignInStep::SecondStep => "{$base}/sign-in/second-step",
            SignInStep::GateSwitchedOff => "{$base}/sign-in/gates/keep-account",
            SignInStep::GateSetPin => "{$base}/sign-in/gates/set-pin",
            SignInStep::GateEnrol => "{$base}/sign-in/gates/enrol",
            SignInStep::GateConsent => "{$base}/sign-in/gates/consent",
            SignInStep::GatePinReset => "{$base}/pin/forgot",
            SignInStep::SignUpConsent => "{$base}/sign-up/consent",
            SignInStep::SignUpDetails => "{$base}/sign-up/details",
            SignInStep::SignedIn => $base,
            default => "{$base}/sign-in",
        };
    }

    /**
     * Moves the browser to where a sign-in step result points: the ticket into the session, the step remembered, and on
     * the finish the login (regenerated session id), the saved language and text size, and the trust cookie of the account kind.
     */
    public static function follow(Request $request, Surface $surface, SignInResult $result): RedirectResponse
    {
        $session = $request->session();
        if ($result->signedIn() && $result->user !== null && $result->deviceSessionId !== null) {
            $next = KeptWish::take($request, $surface) ?? self::base($surface);
            app(SignInFlow::class)->logIn($result->user, $result->deviceSessionId, $surface, $session);
            if ($result->recoveryCodes !== null) {
                $session->flash('security.recovery_codes', $result->recoveryCodes);
            }
            $response = redirect($result->recoveryCodes !== null ? self::base($surface).'/settings/security' : $next, 303);
            foreach (UiPreferences::savedCookies($request, $result->user) as $cookie) {
                $response->withCookie($cookie);
            }
            if ($result->trustToken !== null) {
                $response->withCookie(self::trustCookie($result->user->account_kind, $result->trustToken));
            }

            return $response;
        }

        if ($result->step === SignInStep::GatePinReset) {
            foreach (WebSignIn::PROGRESS_KEYS as $key) {
                $session->forget($key);
            }
            $session->flash(AuthProblem::FLASH, ['code' => 'pin_reset_required', 'minutes' => null]);

            return redirect(self::stepUrl($surface, $result->step), 303);
        }

        if ($result->ticket !== null) {
            $session->put(RateLimits::SESSION_TICKET, $result->ticket);
        }
        if ($result->step === SignInStep::ChooseAccount) {
            $session->put(WebSignIn::ACCOUNTS, $result->accounts);
        }
        if ($result->totp !== null) {
            $session->flash(WebSignIn::TOTP, $result->totp);
        }
        $session->put(WebSignIn::STEP, $result->step->value);
        $session->put(WebSignIn::SURFACE, $surface->value);

        return redirect(self::stepUrl($surface, $result->step), 303);
    }

    public static function trustCookie(string $accountKind, string $token): \Symfony\Component\HttpFoundation\Cookie
    {
        return Cookie::make(Surface::trustCookie($accountKind), $token, self::TRUST_COOKIE_MINUTES, '/', null,
            ! app()->environment('local'), true, false, 'lax');
    }

    /** The step this browser is on for this surface, or null (no sign-in in progress here). */
    public static function currentStep(Request $request, Surface $surface): ?string
    {
        $session = $request->session();
        if ($session->get(WebSignIn::SURFACE) !== $surface->value) {
            return null;
        }
        $step = $session->get(WebSignIn::STEP);

        return is_string($step) ? $step : null;
    }

    /** Back to the start of the sign-in with "This step has expired" (no state kept). */
    public static function restart(Request $request, Surface $surface, string $code = 'ticket_invalid'): RedirectResponse
    {
        foreach (WebSignIn::PROGRESS_KEYS as $key) {
            $request->session()->forget($key);
        }
        $request->session()->flash(AuthProblem::FLASH, ['code' => $code, 'minutes' => null]);

        return redirect(self::base($surface).'/sign-in', 303);
    }
}
