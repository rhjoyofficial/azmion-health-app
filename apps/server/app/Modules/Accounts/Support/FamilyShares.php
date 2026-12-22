<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\Access\RevokeAccess;
use App\Modules\Accounts\Actions\Invitations\EndSentInvitations;
use App\Modules\Accounts\Models\AccessGrant;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ends the family shares between an adult who left and the group (plan-WP-08 decision 16), in both directions: what the
 * leaver could open of the group's people, and what the leaver opened of their own record to the group's adults. Two
 * people who still share another family keep theirs. Only `family_share` rows: a caregiver link is ended by itself.
 * PersonAccess answers null for these anyway; the revoke keeps the sharing page true. Called after `left_at` is set.
 */
final class FamilyShares
{
    public function __construct(private readonly RevokeAccess $revoke, private readonly EndSentInvitations $invitations) {}

    public function end(User $actor, string $groupId, Person $leaver, User $leaverUser): void
    {
        $live = fn (): \Illuminate\Database\Eloquent\Builder => AccessGrant::query()
            ->where('source', 'family_share')->where('grantee_type', 'user')->whereNull('revoked_at');

        $held = $live()->where('grantee_id', $leaverUser->id)
            ->whereIn('person_id', $this->peopleOf($groupId))
            ->whereNotIn('person_id', $this->stillWith($leaver->id));
        $given = $live()->where('person_id', $leaver->id)
            ->whereIn('grantee_id', Person::query()->select('user_id')->whereNotNull('user_id')->whereIn('id', $this->peopleOf($groupId)))
            ->whereNotIn('grantee_id', Person::query()->select('user_id')->whereNotNull('user_id')->whereIn('id', $this->stillWith($leaver->id)));

        foreach ($held->orderBy('id')->get()->concat($given->orderBy('id')->get()) as $grant) {
            $this->revoke->handle($actor, $grant, 'left_family');
        }
    }

    /** The caregivers the leaver has asked for the group's people. By itself and later than end(): after the user rows (EndSentInvitations). */
    public function endInvitations(string $groupId, User $leaverUser): void
    {
        $this->invitations->endCaregiversOf($leaverUser->id, $groupId);
    }

    /** Everyone who is in the group now. */
    private function peopleOf(string $groupId): Builder
    {
        return DB::table('family_members')->select('person_id')->where('family_group_id', $groupId)->whereNull('left_at');
    }

    /** Everyone the leaver is still in a family with, as an adult of it. */
    private function stillWith(string $personId): Builder
    {
        return DB::table('family_members as m')->select('m.person_id')->whereNull('m.left_at')
            ->whereIn('m.family_group_id', DB::table('family_members as mine')->select('mine.family_group_id')
                ->where('mine.person_id', $personId)->whereNull('mine.left_at')->whereIn('mine.member_role', ['holder', 'adult']));
    }
}
