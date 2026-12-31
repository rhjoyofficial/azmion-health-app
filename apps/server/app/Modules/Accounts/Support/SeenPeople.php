<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PrivacyRule;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose name this login may still read in the notices it once got (plan-WP-15 decision 16). PersonAccess stays the only judge: any
 * basis today, or the record of a removed or switched-off dependant that a manager can still bring back.
 *
 * An adult of the own family has no basis, because their records are theirs. Yet "X joined your family, remove them if this is the
 * wrong person" has to be read. So the family counts too, but only for the texts of FAMILY_NEWS, which are about being a member and
 * nothing else. Somebody whose care ended goes on living in the same family, and must not go on reading the old news about it.
 */
final class SeenPeople
{
    /** The notices about who is in the family. A key that is not here gets nothing from the family tie. */
    public const array FAMILY_NEWS = [
        'accounts.invitation_accepted', 'accounts.family_member_left', 'accounts.dependant_removed',
        'accounts.own_account_offer', 'accounts.own_account_move_started', 'accounts.own_account_move_refused',
        'accounts.own_account_move_stopped', 'accounts.own_account_move_done',
    ];

    public function __construct(private readonly PersonAccess $access) {}

    /**
     * Reads what has() and PersonAccess ask about all these people in one statement, for a page of notices.
     *
     * @param  list<string>  $personIds
     */
    public function readAhead(User $viewer, array $personIds): void
    {
        $this->access->readAhead(array_map(fn (string $personId): array => [$viewer->id, $personId], $personIds));
    }

    /**
     * PrivacyFilter::hiddenIds() for many people at once, by the rules of this type alone (a prescription is hidden with its consult too: ask PrivacyFilter). The person and a
     * manager of the family see everything. The caller has asked before whether the viewer may see anything of them.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public function hiddenIds(User $viewer, array $personIds, HiddenItemType $type): array
    {
        $partly = array_values(array_filter($personIds, fn (string $personId): bool => ! in_array($this->access->anyBasis($viewer, $personId), [PersonBasis::Own, PersonBasis::FamilyManager], true)));

        return $partly === [] ? [] : array_values(PrivacyRule::query()->where('item_type', $type->value)->whereIn('person_id', $partly)
            ->where(fn (Builder $whom) => $whom->whereNull('hidden_from_user_id')->orWhere('hidden_from_user_id', $viewer->id))
            ->distinct()->pluck('item_id')->map(strval(...))->all());
    }

    /** The person, or a manager of the family: whoever decides for them. */
    public function manages(User $viewer, string $personId): bool
    {
        return in_array($this->access->basis($viewer, $personId, Scope::Manage), [PersonBasis::Own, PersonBasis::FamilyManager], true);
    }

    public function has(User $viewer, string $personId): bool
    {
        return $this->access->anyBasis($viewer, $personId) !== null
            || $this->access->basis($viewer, $personId, Scope::RemovedRecord) !== null
            || $this->access->basis($viewer, $personId, Scope::SwitchedOffRecord) !== null;
    }

    /**
     * Those of these people who live in a family of this login today; nobody who is removed, switched off or erased.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public function inFamily(User $viewer, array $personIds): array
    {
        return $personIds === [] ? [] : array_values(Person::query()->open()->whereIn('persons.id', $personIds)
            ->whereExists(fn ($tie) => $tie->selectRaw('1')->from('family_members as theirs')
                ->join('family_members as mine', 'mine.family_group_id', '=', 'theirs.family_group_id')
                ->join('persons as me', 'me.id', '=', 'mine.person_id')
                ->whereColumn('theirs.person_id', 'persons.id')->whereNull('theirs.left_at')
                ->where('me.user_id', $viewer->id)->whereNull('mine.left_at')->whereIn('mine.member_role', ['holder', 'adult']))
            ->pluck('persons.id')->map(strval(...))->all());
    }
}
