<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\SensitiveAction;
use App\Modules\Accounts\Support\SwitchedOff;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The holder hands the family to another live adult of it (plan-WP-08 decision 16). In one transaction: the old holder
 * row becomes `adult`, the new row `holder`, then the group points at it (holder_user_id follows by trigger). It hands
 * over who may invite and remove, so it needs a step-up and no cool-off. An adult who already holds a family of their
 * own cannot take a second one (decision 12, `family_members_one_held_group`), and nor can one who is switched off (CR-28):
 * nobody could invite, remove or keep for as long as they are.
 */
final class TransferHolder
{
    public function __construct(
        private readonly Families $families,
        private readonly SensitiveAction $sensitive,
        private readonly EndSentInvitations $invitations,
        private readonly SwitchedOff $switchedOff,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $groupId, string $memberId): FamilyGroup
    {
        $this->families->holder($actor, $groupId);
        $this->sensitive->check($actor);

        return DB::transaction(function () use ($actor, $groupId, $memberId): FamilyGroup {
            $group = $this->families->lock($groupId);
            $old = $this->families->holder($actor, $groupId);
            $new = FamilyMember::query()->whereKey($memberId)->where('family_group_id', $groupId)->where('member_role', 'adult')
                ->whereNull('left_at')->first() ?? throw new NotFoundHttpException;
            // True until commit: an accept takes this family row first (decision 33).
            if ($this->switchedOff->isOff($new->person_id)) {
                throw new AccountsProblem('member_holds_family', 409);
            }

            $now = $this->clock->now();
            $old->forceFill(['member_role' => 'adult', 'can_manage_dependants' => true, 'updated_at' => $now])->save();
            try {
                DB::transaction(fn (): bool => $new->forceFill(['member_role' => 'holder', 'can_manage_dependants' => true, 'updated_at' => $now])->save());
            } catch (UniqueConstraintViolationException) {
                throw new AccountsProblem('member_holds_family', 409);
            }
            $group->forceFill(['holder_member_id' => $new->id, 'updated_at' => $now])->save();
            $this->audit->audit('family_group.holder_transferred', $group, before: ['holder_member_id' => $old->id], after: ['holder_member_id' => $new->id]);
            $next = User::query()->findOrFail((string) Person::query()->whereKey($new->person_id)->value('user_id'));
            AccountNotices::sendAfterCommit($next, 'accounts.holder_transferred', ['family' => $group->name]);
            $this->families->syncRoles($groupId);
            // After the user rows (EndSentInvitations): an invitation of the old holder could not be used any more.
            $this->invitations->endFamilyAdults($groupId);

            return $group->refresh();
        }, 2);
    }
}
