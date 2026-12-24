<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\IssuedTicket;
use App\Modules\Foundation\Support\TicketKind;

/**
 * The code of a new applicant (plan-WP-11 decision 5): a right one gives a sign-up ticket of the console, single use, with
 * the proven number in its encrypted state. A number that a doctor account took since the code went out gets the one answer
 * for every code that does not pass, so this step never says who has an account.
 */
final class StartDoctorSignUp
{
    /** The state member of the ticket that holds the proven number (E.164). */
    public const string PHONE = 'phone';

    public function __construct(
        private readonly VerifyCode $codes,
        private readonly IssueTicket $tickets,
    ) {}

    /** @throws CodeProblem phone_invalid, code_invalid */
    public function handle(string $phone, string $code): IssuedTicket
    {
        $check = $this->codes->handle($phone, CodePurpose::DoctorSignUp->value, Surface::Console, $code, CodePurpose::DoctorSignUp);
        if (! $check->passed) {
            throw $check->problem();
        }
        if (User::query()->where('phone_hash', Bytea::literal($check->phoneHash))->where('account_kind', 'doctor')->exists()) {
            throw CodeProblem::codeInvalid(null);
        }

        return $this->tickets->handle(TicketKind::SignUp, Surface::Console, $check->phoneHash, 'doctor', null, state: [self::PHONE => $check->e164]);
    }
}
