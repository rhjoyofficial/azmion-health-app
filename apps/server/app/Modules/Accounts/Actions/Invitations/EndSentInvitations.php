<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\AccountInvitation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Ends what a locked account has sent, of every kind (review RW8AF, F1), and the invitations of adults a holder leaves
 * behind when the family is handed over (decision 16): `cancelled`, as when the sender takes an
 * invitation back, with the reason in the audit row. An invitation the account has received stays: it is the sender's.
 *
 * Lock order of the module: groups, persons, users, and an invitation row after them. LockAccount holds the user row when
 * it calls this, so whoever takes both takes the user first (AcceptInvitation, LeaveFamily, TransferHolder).
 */
final class EndSentInvitations implements SentInvitations
{
    public const string REASON = 'account_locked';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function endAll(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the invitations of an account end in the transaction that locks it');
        }
        $this->end(AccountInvitation::query()->where('invited_by', $userId), self::REASON);
    }

    /** Under the lock of the group: the new holder decides anew who comes in. */
    public function endFamilyAdults(string $groupId): void
    {
        $this->end(AccountInvitation::query()->where('family_group_id', $groupId)->where('kind', 'family_adult'), 'holder_transferred');
    }

    /** @param  Builder<AccountInvitation>  $which */
    private function end(Builder $which, string $reason): void
    {
        $now = $this->clock->now();
        foreach ($which->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $sent) {
            $sent->forceFill(['status' => 'cancelled', 'updated_at' => $now])->save();
            $this->audit->audit('invitation.cancelled', $sent, before: ['status' => 'pending'], after: ['status' => 'cancelled'], reason: $reason);
        }
    }
}
