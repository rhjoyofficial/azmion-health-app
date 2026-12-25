<?php

declare(strict_types=1);

namespace App\Modules\Foundation\SignIn;

use App\Core\Http\RateLimits;

/**
 * The web session keys of a sign-in in progress (plan-WP-07 decision 9: the ticket lives in the encrypted session,
 * never in a URL or a hidden field). The phone hash and the ticket use the keys the limiters read
 * (RateLimits::SESSION_PHONE_HASH, RateLimits::SESSION_TICKET), so the limiter and the handler count the same thing.
 */
final class WebSignIn
{
    /** Which surface the sign-in in progress belongs to. */
    public const string SURFACE = 'sign_in.surface';

    /** The step the browser is on (SignInStep value, or `phone`). */
    public const string STEP = 'sign_in.step';

    /** The number being signed in (E.164): kept for "Resend code" (group E posts `{resend: true}` with no phone). */
    public const string PHONE = 'sign_in.phone';

    /** The account kinds to choose from (R24). */
    public const string ACCOUNTS = 'sign_in.accounts';

    /** When "Resend code" may be pressed again (unix seconds). */
    public const string RESEND_AT = 'sign_in.resend_at';

    /** The flow: `sign_in` or `pin_reset` (forgot PIN, R1). */
    public const string FLOW = 'sign_in.flow';

    /**
     * A notice for the next sign-in page (`signed_out`, `signed_out_idle`, `signed_out_unsaved`,
     * `signed_out_other_surface`, `freeze_done`).
     */
    public const string NOTICE = 'sign_in.notice';

    /** An authenticator enrolment to show once on the enrol page (flash). */
    public const string TOTP = 'sign_in.totp';

    /** The sign-up ticks and versions between the consent and details steps (WB-15). */
    public const string SIGN_UP_TICKS = 'sign_in.sign_up_ticks';

    /** Seconds before "Resend code" may be pressed again (UI pacing; the real limit is `otp_send`). */
    public const int RESEND_SECONDS = 30;

    public const array PROGRESS_KEYS = [
        self::SURFACE, self::STEP, self::PHONE, self::ACCOUNTS, self::RESEND_AT, self::FLOW, self::TOTP, self::SIGN_UP_TICKS,
        RateLimits::SESSION_PHONE_HASH, RateLimits::SESSION_TICKET,
    ];
}
