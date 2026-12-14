<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;

/**
 * "This was not me" (plan-WP-07 decision 38, R12): the link sent to the old number after a phone move. The GET only
 * asks (a link preview or a scanner never freezes anything); the POST with CSRF spends the single-use `freeze` ticket
 * (72 h) and, in the same transaction, locks the account, signs every device out and queues the support task.
 */
final class FreezeFromLink
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly LockAccount $lock,
    ) {}

    /** Is the link still good (for the confirm page)? Never throws. */
    public function isValid(string $token): bool
    {
        try {
            $this->tickets->find($token, TicketKind::Freeze, Surface::PatientWeb);
        } catch (CodeProblem) {
            return false;
        }

        return true;
    }

    /** @throws CodeProblem ticket_invalid, ticket_used */
    public function handle(string $token): void
    {
        DB::transaction(function () use ($token): void {
            $row = $this->tickets->consume($token, TicketKind::Freeze, Surface::PatientWeb);
            $this->lock->byOwnerLink((string) $row->getAttribute('user_id'));
        });
    }
}
