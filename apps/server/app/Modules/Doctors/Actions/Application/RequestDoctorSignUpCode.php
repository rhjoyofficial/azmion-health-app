<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\CodeRequested;

/**
 * The code of the public doctor sign-up (plan-WP-11 decision 5). The purpose is set here, by the server, and never read from
 * a request. Nothing tells the caller whether a code went out: a number that has a doctor account gets none (DeliverCode).
 */
final class RequestDoctorSignUpCode
{
    public function __construct(private readonly RequestCode $codes) {}

    /** @throws CodeProblem phone_invalid, sms_unavailable, too_many_attempts */
    public function handle(string $phone, string $locale): CodeRequested
    {
        return $this->codes->handle($phone, CodePurpose::DoctorSignUp->value, Surface::Console, $locale, serverPurpose: CodePurpose::DoctorSignUp);
    }
}
