<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\IssuedTicket;
use App\Modules\Foundation\Support\TicketKind;

/**
 * The guest's code of the lost-number page (plan-WP-08 decision 37): only a `phone_move_new` code passes. A right one gives
 * a `phone_move` ticket: of no account, single use, tied to the number just proven (its hash, and the number itself
 * encrypted in the ticket's state, as a sign-up ticket carries it). A wrong one was counted and committed by VerifyCode.
 */
final class CheckNumberMoveCode
{
    /** The state member of the ticket that holds the proven number (E.164). */
    public const string PHONE = 'phone';

    public function __construct(
        private readonly VerifyCode $codes,
        private readonly IssueTicket $tickets,
    ) {}

    /** @throws CodeProblem phone_invalid, code_invalid */
    public function handle(Surface $surface, string $phone, string $code): IssuedTicket
    {
        $check = $this->codes->handle($phone, CodePurpose::PhoneMoveNew->value, $surface, $code, CodePurpose::PhoneMoveNew);
        if (! $check->passed) {
            throw $check->problem();
        }

        return $this->tickets->handle(TicketKind::PhoneMove, $surface, $check->phoneHash, 'patient', null, state: [self::PHONE => $check->e164]);
    }
}
