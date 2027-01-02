<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditContext;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Notify\Outbox;
use App\Core\Notify\Pot;
use App\Core\Notify\Sms\SmsSender;
use App\Core\Phone\BdPhone;
use App\Models\User;
use App\Modules\Foundation\Fraud\CodeFlood;
use App\Modules\Foundation\Jobs\DeliverCode;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\KnownDevice;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeRequested;
use Illuminate\Support\Str;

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
 *    decision 6), the same answer. A number that ran into it stands in the message log once a day, for the admins.
 *
 * Who proves to be the owner has both counts for themself, and strangers who type the number cannot use them up: a device that
 * was signed in with the login of this number before (KnownDevice, looked up only when a token was sent), or the signed-in
 * login that asks for a code to its own number. All devices of a login share its count: every sign-in can make one more of them.
 * A number has at most one login of each of the four kinds, so a day can bring it five times the limit, and with one login
 * twice. A code to any other number is counted at that number.
 */
final class RequestCode
{
    public function __construct(
        private readonly SmsSender $sms,
        private readonly Outbox $outbox,
        private readonly CodeFlood $flood,
        private readonly AuditContext $context,
    ) {}

    /**
     * @param  string  $phone  as typed
     * @param  string  $purpose  as asked (`sign_in`, `sign_up`, `staff_sign_in`, `pin_reset`, ...)
     * @param  User|null  $user  the signed-in account that asks
     * @param  CodePurpose|null  $serverPurpose  a server-only purpose (plan-WP-08 decision 14): when given it replaces
     *                                           what the request asked for; it is never read from a request
     * @param  DeviceInfo|null  $device  of a guest, with the trust tokens it sent
     * @param  User|null  $askedBy  the health worker who asks for a code to the number of somebody beside them; it opens only for them
     * @param  string|null  $asksFor  what a consent_proof is a yes to; it is written with the code
     *
     * @throws CodeProblem
     */
    public function handle(string $phone, string $purpose, Surface $surface, string $locale = 'bn', ?User $user = null, ?CodePurpose $serverPurpose = null, ?DeviceInfo $device = null, ?User $askedBy = null, ?string $asksFor = null): CodeRequested
    {
        $e164 = BdPhone::tryParse($phone) ?? throw CodeProblem::phoneInvalid();

        $asked = $serverPurpose ?? CodePurpose::forRequest($purpose, $surface) ?? throw CodeProblem::purposeNotAllowed();
        $asked->assertAsker($askedBy?->id);
        // The phone move codes belong to the signed-in account; no other purpose carries a user to the job.
        $userId = null;
        if (in_array($asked, [CodePurpose::PhoneChangeOld, CodePurpose::PhoneChangeNew], true)) {
            $userId = $user->id ?? throw CodeProblem::purposeNotAllowed();
        }

        if (! $this->sms->available()) {
            throw CodeProblem::smsUnavailable();
        }

        $phoneHash = BlindIndex::of(BlindIndex::PHONE, $e164);
        // For a person to look at, never a refusal: a list that cannot be written stops no code. Most callers tell no device, so the
        // address of the request counts.
        rescue(fn () => $this->flood->asked($phoneHash, $device->ip ?? $this->context->ip()));
        $own = self::ownCount($user, $device, $surface, $phoneHash);
        $wait = RateLimits::hitPhone('otp_send', 'per_phone', $phoneHash, $own);
        if ($wait === null) {
            // The day counts codes, so a request the short limit refuses does not use it up.
            $wait = RateLimits::hitPhone('otp_number_day', 'per_phone', $phoneHash, $own);
            if ($wait !== null && $own === null) {
                rescue(fn () => $this->outbox->numberLimitReached($e164, $surface->isPatientSide() ? Pot::CodeNew : Pot::CodeStaff));
            }
        }
        if ($wait !== null) {
            throw CodeProblem::tooManyAttempts($wait);
        }

        DeliverCode::dispatch($e164, $asked, $surface, $locale === 'en' ? 'en' : 'bn', $userId, (string) Str::uuid7(), $own !== null, $askedBy?->id, $asksFor);

        return new CodeRequested($e164, $phoneHash, $asked, $surface);
    }

    private static function ownCount(?User $user, ?DeviceInfo $device, Surface $surface, string $phoneHash): ?string
    {
        if ($user !== null && is_string($user->phone_hash) && hash_equals($user->phone_hash, $phoneHash)) {
            return 'login:'.$user->id;
        }
        $userId = $device === null ? null : KnownDevice::of($device, $surface, $phoneHash);

        return $userId === null ? null : 'login:'.$userId;
    }
}
