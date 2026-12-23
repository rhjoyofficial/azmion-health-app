<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyShares;
use App\Modules\Accounts\Support\LostRequests;
use Illuminate\Support\Facades\DB;

/**
 * An adult leaves a family by themself (plan-WP-08 decision 16, G-01). The last adult of a family with dependants stays
 * (409 `last_adult_with_dependants`, the trigger is the backstop); a holder with other adults hands the family over
 * first (409 `holder_must_transfer`). A holder left alone dissolves the group by leaving: the rows stay as history and
 * what it still had waiting is cancelled. No step-up: it only takes access away.
 */
final class LeaveFamily
{
    public function __construct(
        private readonly Families $families,
        private readonly FamilyShares $shares,
        private readonly LostRequests $requests,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $groupId): void
    {
        $this->families->adult($actor, $groupId);

        DB::transaction(function () use ($actor, $groupId): void {
            $group = $this->families->lock($groupId);
            // The person first: adult() then names FAD, the role this is done in (decision 4).
            $person = $this->families->ownPerson($actor);
            $row = $this->families->adult($actor, $groupId);
            $others = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->whereKeyNot($row->id)->pluck('member_role');
            $adultsStay = $others->contains(fn (string $role): bool => $role !== 'dependant');
            if (! $adultsStay && $others->isNotEmpty()) {
                throw new AccountsProblem('last_adult_with_dependants', 409);
            }
            if ($row->member_role === 'holder' && $adultsStay) {
                throw new AccountsProblem('holder_must_transfer', 409);
            }

            $now = $this->clock->now();
            $this->families->mapped(fn (): bool => $row->forceFill(['left_at' => $now, 'updated_at' => $now])->save());
            $this->audit->audit('family_member.left', $row, before: ['left_at' => null], after: ['left_at' => $now->toIso8601ZuluString('microsecond')]);
            $this->shares->end($actor, $groupId, $person, $actor);
            if ($adultsStay) {
                $holder = User::query()->findOrFail($group->holder_user_id);
                AccountNotices::sendAfterCommit($holder, 'accounts.family_member_left', ['name' => $person->display_name], personId: $person->id);
            }
            $this->families->syncRoles($groupId, $actor);
            // The data requests they made for the family's dependants end with the right to ask, after the user rows (RW8D1).
            $this->requests->closeOf($actor, $groupId);
            $this->shares->endInvitations($groupId, $actor);
            if (! $adultsStay) {
                // After the user rows: the lock of an account holds its user row and then ends its invitations.
                $this->cancelWaiting($groupId);
            }
        }, 2);
    }

    /** The invitations of a dissolved group: nobody is left to let anyone in. */
    private function cancelWaiting(string $groupId): void
    {
        $now = $this->clock->now();
        foreach (AccountInvitation::query()->where('family_group_id', $groupId)->where('status', 'pending')->orderBy('id')->lockForUpdate()->get() as $waiting) {
            $waiting->forceFill(['status' => 'cancelled', 'updated_at' => $now])->save();
            $this->audit->audit('invitation.cancelled', $waiting, before: ['status' => 'pending'], after: ['status' => 'cancelled'], reason: 'family_dissolved');
        }
    }
}
