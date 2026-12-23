<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Erasure;

use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;

/**
 * Who takes a family over when its holder is erased (plan-WP-08 decision 33: "holder hand-over first when another adult
 * exists"). The adult who was there longest, with an active login and a record in use, who holds no family of their own
 * (the database allows one). In a family with dependants only an adult who manages them already: an erasure gives nobody a
 * child's record that the family did not give them. A switched-off adult is never chosen, as in TransferHolder.
 *
 * When adults are left and none of them can take it, nothing is erased: the request stops with STOPPED_BY and staff help
 * the family to hand it over first.
 */
final class FamilySuccessor
{
    public const string STOPPED_BY = 'family_without_holder';

    public function of(string $groupId, string $leavingPersonId): ?FamilyMember
    {
        $live = fn () => FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at');
        $withDependants = $live()->where('member_role', 'dependant')->exists();

        return $live()->where('member_role', 'adult')->where('person_id', '<>', $leavingPersonId)
            ->when($withDependants, fn ($adults) => $adults->where('can_manage_dependants', true))
            ->whereIn('person_id', Person::query()->open()->select('id')->whereHas('user', fn ($login) => $login->where('status', 'active')))
            ->whereNotIn('person_id', FamilyMember::query()->select('person_id')->where('member_role', 'holder')->whereNull('left_at'))
            ->orderBy('joined_at')->orderBy('id')->first();
    }

    /** The person holds a family whose other adults cannot take it over now. */
    public function isMissingFor(string $personId): bool
    {
        $held = FamilyMember::query()->where('person_id', $personId)->where('member_role', 'holder')->whereNull('left_at')->pluck('family_group_id');
        foreach ($held as $groupId) {
            $others = FamilyMember::query()->where('family_group_id', $groupId)->whereNull('left_at')->where('member_role', 'adult')->exists();
            if ($others && $this->of((string) $groupId, $personId) === null) {
                return true;
            }
        }

        return false;
    }
}
