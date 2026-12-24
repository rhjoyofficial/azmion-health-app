<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Invitations;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\SentInvitations;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Ends what an account has sent, of every kind, when it is locked or taken back by its owner (review RW8AF, F1), and the
 * invitations of adults a holder leaves behind when the family is handed over (decision 16): `cancelled`, as when the
 * sender takes an invitation back, with the reason in the audit row. The same for the caregiver invitations of an adult who
 * leaves a family or is taken out of it. An invitation the account has received stays: it is the sender's.
 *
 * Lock order of the module: groups, persons, users, and an invitation row after them. The callers of endAll() hold the user
 * row, so whoever takes both takes the user first (AcceptInvitation, LeaveFamily, TransferHolder).
 */
final class EndSentInvitations implements SentInvitations
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function endAll(string $userId, string $reason): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('the invitations of an account end in the transaction that holds its row');
        }
        $this->end(AccountInvitation::query()->where('invited_by', $userId), $reason);
    }

    /** Under the lock of the group: the new holder decides anew who comes in. */
    public function endFamilyAdults(string $groupId): void
    {
        $this->end(AccountInvitation::query()->where('family_group_id', $groupId)->where('kind', 'family_adult'), 'holder_transferred');
    }

    /**
     * An adult has left this family: they manage none of its people any more, so nobody is let in on their word, also not when
     * they come back (review RW8AF2, finding 3). Called after `left_at` is set and after the user rows. What they have sent
     * for themself, or as an adult of another family, stays.
     */
    public function endCaregiversOf(string $userId, string $groupId): void
    {
        $this->end(AccountInvitation::query()->where('invited_by', $userId)->where('kind', 'caregiver')
            ->whereIn('person_id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->whereNull('left_at')), 'right_ended');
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
