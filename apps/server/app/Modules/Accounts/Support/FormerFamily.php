<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who answers for a dependant that was removed and not brought back, however long ago (plan-WP-08, decisions after review
 * RW8D1: H1 and M4): the managers of the group the person was removed from, who manage it today and managed it at that
 * moment (decision 49). Somebody who left and came back has a new row, and the older one still speaks for them; somebody
 * who came in afterwards gets nothing. They have no access to the record any more (PersonAccess says null past the restore
 * window). This one reader says who takes an export that operations opened, who hears of a deletion of the record, and whom
 * the doctor on duty calls about a dangerous value they typed (plan-WP-18 decision 38);
 * nothing else may ask it for access. PersonAccess and the lists add the window to the same rule (sql()): one rule, one place.
 */
final class FormerFamily
{
    /**
     * The rule as an SQL condition; both arguments are written in this code, never input: a column (no table alias used in
     * the rule: d, m, mp, l) or a placeholder. The group is the one of the person's last row as a dependant.
     *
     * @param  literal-string  $person
     * @param  literal-string  $login
     * @return literal-string
     */
    public static function sql(string $person, string $login): string
    {
        return <<<SQL
            EXISTS (
                SELECT 1 FROM family_members d
                JOIN persons removed ON removed.id = d.person_id
                JOIN family_members m ON m.family_group_id = d.family_group_id
                JOIN persons mp ON mp.id = m.person_id
                WHERE d.person_id = {$person} AND d.member_role = 'dependant'
                  AND d.left_at = (SELECT max(l.left_at) FROM family_members l WHERE l.person_id = d.person_id AND l.member_role = 'dependant')
                  AND removed.deleted_at IS NOT NULL AND removed.erased_at IS NULL AND removed.user_id IS NULL
                  AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants
                  AND mp.user_id = {$login} AND mp.erased_at IS NULL
                  AND EXISTS (
                      SELECT 1 FROM family_members then_in
                      WHERE then_in.family_group_id = d.family_group_id AND then_in.person_id = m.person_id
                        AND then_in.member_role IN ('holder', 'adult') AND then_in.can_manage_dependants
                        AND then_in.joined_at <= d.left_at AND (then_in.left_at IS NULL OR then_in.left_at >= d.left_at)
                  )
            )
            SQL;
    }

    /** @return list<User> the managers with an active login, in id order */
    public function managersOf(string $personId): array
    {
        return array_values(User::query()->where('status', 'active')->whereRaw(self::sql('?', 'users.id'), [$personId])->orderBy('id')->get()->all());
    }

    public function manages(User $user, string $personId): bool
    {
        return $this->managedBy(Person::query()->whereKey($personId), $user)->exists();
    }

    /**
     * Only the people $user managed until they were removed, for a list that is one query.
     *
     * @param  Builder<Person>  $people
     * @return Builder<Person>
     */
    public function managedBy(Builder $people, User $user): Builder
    {
        return $people->whereRaw(self::sql('persons.id', '?'), [$user->id]);
    }
}
