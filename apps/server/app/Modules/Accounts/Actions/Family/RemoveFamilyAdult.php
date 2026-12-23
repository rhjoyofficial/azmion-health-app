<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Family;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\AccountNotices;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\Families;
use App\Modules\Accounts\Support\FamilyShares;
use App\Modules\Accounts\Support\LostRequests;
use App\Modules\Accounts\Support\Moves\OwnAccountWait;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The holder takes an adult out of the family (plan-WP-08 decision 16, G12): never themself (LeaveFamily) and never a
 * dependant (RemoveDependant). The adult keeps their own record and loses the family's at once. No step-up: it only
 * takes access away, and a wrong acceptance must be undone in one tap (decision 14). While the deletion of a dependant of
 * this family waits, an adult who manages dependants stays (409 `deletion_waiting`, CR-28): each manager can keep the child
 * alone, and the holder must not put the other parent out before they press "Keep". A deletion this adult asked for
 * protects them from nothing (review RW8F0, L4): while it is open it ends with the removal (LostRequests), and an accepted
 * one stays for the holder, who can keep the child. The same for a child who is being moved to an own account: until the days
 * of this adult to object are over they stay (409 `own_account_move_waiting`, decision 38), or the holder would end the wait
 * by taking them out; the adult who started the move is not held. Leaving by oneself stays possible.
 */
final class RemoveFamilyAdult
{
    public function __construct(
        private readonly Families $families,
        private readonly FamilyShares $shares,
        private readonly LostRequests $requests,
        private readonly OwnAccountWait $moves,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(User $actor, string $groupId, string $memberId): void
    {
        $this->families->holder($actor, $groupId);

        DB::transaction(function () use ($actor, $groupId, $memberId): void {
            $group = $this->families->lock($groupId);
            $this->families->holder($actor, $groupId);
            $row = Str::isUuid($memberId) ? FamilyMember::query()->whereKey($memberId)->where('family_group_id', $groupId)
                ->where('member_role', 'adult')->whereNull('left_at')->first() : null;
            $row ?? throw new NotFoundHttpException;
            $person = Person::query()->findOrFail($row->person_id);
            $removed = User::query()->findOrFail($person->user_id);
            if ($row->can_manage_dependants && $this->deletionWaits($groupId, $removed)) {
                throw new AccountsProblem('deletion_waiting', 409);
            }
            $until = $row->can_manage_dependants ? $this->moves->objectionOf($groupId, $removed) : null;
            if ($until !== null) {
                throw new AccountsProblem('own_account_move_waiting', 409, values: ['date' => DateFormat::date($until)]);
            }

            $now = $this->clock->now();
            $this->families->mapped(fn (): bool => $row->forceFill(['left_at' => $now, 'updated_at' => $now])->save());
            $this->audit->audit('family_member.removed', $row, before: ['left_at' => null], after: ['left_at' => $now->toIso8601ZuluString('microsecond')]);
            $this->shares->end($actor, $groupId, $person, $removed);
            AccountNotices::sendAfterCommit($removed, 'accounts.family_member_removed', ['family' => $group->name]);
            $this->families->syncRoles($groupId, $removed);
            // The data requests they made for the family's dependants end with the right to ask, after the user rows (RW8D1).
            $this->requests->closeOf($removed, $groupId);
            $this->shares->endInvitations($groupId, $removed);
        }, 2);
    }

    /** A deletion of a dependant of this family is asked, or accepted and waits for its date, by anybody but the adult to remove. */
    private function deletionWaits(string $groupId, User $removed): bool
    {
        return DataRightsRequest::query()->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)
            ->whereRaw('requested_by IS DISTINCT FROM ?', [$removed->id])
            ->whereIn('person_id', FamilyMember::query()->select('person_id')->where('family_group_id', $groupId)->where('member_role', 'dependant')->whereNull('left_at'))
            ->exists();
    }
}
