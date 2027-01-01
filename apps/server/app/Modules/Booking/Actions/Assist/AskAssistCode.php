<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Assist;

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Models\User;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeCheck;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;

/**
 * The code by which a patient lets a health worker help (plan-WP-24 decision 22). It goes to the number that was looked up, its text says who
 * asks, and it opens only for the worker who asked. The one with the purpose `sign_up` registers somebody (decision 27). A number whose account was locked meanwhile gets none, and nothing here says so.
 */
final readonly class AskAssistCode
{
    public function __construct(private RequestCode $codes, private VerifyCode $check) {}

    /** @throws CodeProblem */
    public function send(User $worker, string $phone, string $locale, CodePurpose $purpose = CodePurpose::AssistSession, ?string $asksFor = null): void
    {
        $this->codes->handle($phone, $purpose->value, Surface::Admin, $locale, serverPurpose: $purpose, askedBy: $worker, asksFor: $asksFor);
    }

    /** @throws CodeProblem too many tries for this number; a wrong code is an answer of the check */
    public function verify(User $worker, string $phone, string $code, CodePurpose $purpose = CodePurpose::AssistSession): CodeCheck
    {
        $wait = RateLimits::hitPhone('otp_verify', 'per_phone', BlindIndex::of(BlindIndex::PHONE, $phone));
        if ($wait !== null) {
            throw CodeProblem::tooManyAttempts($wait);
        }

        return $this->check->handle($phone, $purpose->value, Surface::Admin, $code, $purpose, askedBy: $worker);
    }
}
