<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeRequested;

/**
 * The code a guest asks for on the lost-number page (plan-WP-08 decision 37). The purpose `phone_move_new` is set here, by
 * the server, and never read from a request; the code is written for any number and the answer is the same for every one
 * (RequestCode, which also counts `otp_send` per phone before anything is read about the number).
 */
final class RequestNumberMoveCode
{
    public function __construct(private readonly RequestCode $codes) {}

    /** @throws CodeProblem phone_invalid, sms_unavailable, too_many_attempts */
    public function handle(Surface $surface, string $phone, string $locale): CodeRequested
    {
        return $this->codes->handle($phone, CodePurpose::PhoneMoveNew->value, $surface, $locale, serverPurpose: CodePurpose::PhoneMoveNew);
    }
}
