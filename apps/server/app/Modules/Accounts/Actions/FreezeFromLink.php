<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions;

use App\Modules\Accounts\Support\OpenMoves;
use App\Modules\Accounts\Support\ReturnMark;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Support\Facades\DB;

/**
 * "This was not me" (plan-WP-07 decision 38, R12): the link sent to the old number after a phone move, with both codes or by
 * support (plan-WP-08 decision 37). The GET only
 * asks (a link preview or a scanner never freezes anything); the POST with CSRF spends the single-use `freeze` ticket
 * (72 h) and, in the same transaction, locks the account, signs every device out, rejects any phone move still open
 * and queues the support task. It works for every account, also the only active admin (owner decision, B-N9).
 */
final class FreezeFromLink
{
    public function __construct(
        private readonly ConsumeTicket $tickets,
        private readonly LockAccount $lock,
        private readonly OpenMoves $open,
        private readonly ReturnMark $mark,
        private readonly SecondStepLock $rows,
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

    /**
     * Rows of a phone move in the lock order ConfirmPhoneChange owns: the account and the open `phone_change`
     * tickets (LockAccount::byOwnerLink), then the open requests.
     *
     * @throws CodeProblem ticket_invalid, ticket_used
     */
    public function handle(string $token): void
    {
        DB::transaction(function () use ($token): void {
            $row = $this->tickets->find($token, TicketKind::Freeze, Surface::PatientWeb);
            $userId = (string) $row->getAttribute('user_id');
            // The account before the ticket: the approval of a way back spends this link while it holds the account's row. Only a
            // patient account has one; for any other the locks of every admin come first (LockAccount::byOwnerLink).
            if ($row->getAttribute('account_kind') === 'patient') {
                $this->rows->lockUser($userId);
            }
            $this->tickets->consume($token, TicketKind::Freeze, Surface::PatientWeb);
            $this->lock->byOwnerLink($userId);
            // The number this link was sent to is the one that may get the account back (plan-WP-08 decision 37, the way back).
            $this->mark->set($userId, (string) $row->getAttribute('phone_hash'), ReturnMark::BY_LINK);
            // B-N9: a phone move still open (started after the one this link belongs to) is stopped with the freeze, and so is
            // a support move that one person has checked already (plan-WP-08 decision 37). Not a way back to the marked number:
            // whoever has the account now holds such a link too, and could end the owner's request with it.
            $this->open->reject($this->open->lock($userId)->reject(ReturnMark::stands(...)), 'the account was frozen from the owner link');
        }, 2);
    }
}
