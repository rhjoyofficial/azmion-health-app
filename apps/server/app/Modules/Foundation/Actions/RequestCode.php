<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeRequested;

/**
 * Ask for a phone code (plan-WP-07 decisions 5 to 8, R1, R3). The answer is the same whatever the phone: the account
 * lookup, the purpose actually stored and the code itself all happen in the queued DeliverCode job, on every surface,
 * so neither the answer nor its timing depends on whether an account exists. In order, each before anything is read
 * about the phone's account:
 * 1. the number must be a Bangladesh mobile (422 `phone_invalid`);
 * 2. the purpose must be one a request may ask for here (422 `purpose_not_allowed`; the server-only ones never);
 * 3. an SMS sender must be bound (503 `sms_unavailable`, from the binding alone);
 * 4. the per-phone limit `rate_limits.otp_send.per_phone`, counted on EVERY request (429 `too_many_attempts`), so the
 *    limit cannot tell an existing number from a missing one; the IP and device parts are the route's `throttle`;
 * 5. the codes of 24 hours to one number, all purposes together: `rate_limits.otp_number_day.per_phone` (plan-WP-15
 *    decision 6), the same answer.
 */
final class RequestCode
{
    public function __construct(private readonly SmsSender $sms) {}

    /**
     * @param  string  $phone  as typed
     * @param  string  $purpose  as asked (`sign_in`, `sign_up`, `staff_sign_in`, `pin_reset`, ...)
     * @param  User|null  $user  the signed-in account, for the phone move codes
     *
     * @throws CodeProblem
     */
    /**
     * @param  CodePurpose|null  $serverPurpose  a server-only purpose (plan-WP-08 decision 14): when given it replaces
     *                                           what the request asked for; it is never read from a request
     */
    public function handle(string $phone, string $purpose, Surface $surface, string $locale = 'bn', ?User $user = null, ?CodePurpose $serverPurpose = null): CodeRequested
    {
        $e164 = BdPhone::tryParse($phone) ?? throw CodeProblem::phoneInvalid();

        $asked = $serverPurpose ?? CodePurpose::forRequest($purpose, $surface) ?? throw CodeProblem::purposeNotAllowed();
        // The phone move codes belong to the signed-in account; no other purpose carries a user to the job.
        $userId = null;
        if (in_array($asked, [CodePurpose::PhoneChangeOld, CodePurpose::PhoneChangeNew], true)) {
            $userId = $user->id ?? throw CodeProblem::purposeNotAllowed();
        }

        if (! $this->sms->available()) {
            throw CodeProblem::smsUnavailable();
        }

        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $e164);
        // The day counts codes, so a request the short limit refuses does not use it up.
        $wait = RateLimits::hitPhone('otp_send', 'per_phone', $phoneHash) ?? RateLimits::hitPhone('otp_number_day', 'per_phone', $phoneHash);
        if ($wait !== null) {
            throw CodeProblem::tooManyAttempts($wait);
        }

        DeliverCode::dispatch($e164, $asked, $surface, $locale === 'en' ? 'en' : 'bn', $userId);

        return new CodeRequested($e164, $phoneHash, $asked, $surface);
    }
}
