<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Facades\DB;

/**
 * Who is the last one who can keep the dependants of a family (plan-WP-08 decision 33), in ONE query: the data rights page
 * says it before the person asks (DataRightsLists), DeletionChecks refuses the accept by it, and the way back of a number
 * asks it for a family some people leave (FamiliesSinceMove). A dependant who is switched off counts as one, else nobody
 * could keep the child.
 *
 * Somebody can keep a dependant while they are a live holder or adult with the manage right, their login is active, their
 * record is in use, and no support number move decides whose number it is.
 */
final class LastKeepers
{
    /** The most names a page shows. */
    private const int NAMES = 50;

    /**
     * The names of the dependants this person would leave with nobody. For an adult without the manage right only when no
     * other adult who is not switched off is left at all: the last-adult rule as the database asks it (003090), so nobody
     * meets the refusal of the database.
     *
     * @return list<string> by name
     */
    public static function leftBy(string $personId): array
    {
        $keeps = self::keeps('o');
        $off = SwitchedOff::sql('o.person_id');

        return array_values(array_map(fn (object $row): string => (string) data_get($row, 'display_name'), DB::select(<<<SQL
            SELECT d_person.display_name
            FROM family_members m
            JOIN family_members d ON d.family_group_id = m.family_group_id AND d.member_role = 'dependant' AND d.left_at IS NULL
            JOIN persons d_person ON d_person.id = d.person_id
            WHERE m.person_id = ? AND m.left_at IS NULL AND m.member_role IN ('holder', 'adult')
              AND NOT EXISTS (
                  SELECT 1 FROM family_members o
                  WHERE o.family_group_id = m.family_group_id AND o.person_id <> m.person_id AND o.left_at IS NULL
                    AND o.member_role IN ('holder', 'adult') AND NOT {$off}
                    AND (NOT m.can_manage_dependants OR {$keeps})
              )
            ORDER BY d_person.display_name, d_person.id
            LIMIT ?
            SQL, [$personId, self::NAMES])));
    }

    /**
     * Has this family dependants, and nobody who can keep them once these people are gone?
     *
     * @param  non-empty-list<string>  $personIds
     */
    public static function noneWithout(string $groupId, array $personIds): bool
    {
        $keeps = self::keeps('o');
        $gone = implode(', ', array_fill(0, count($personIds), '?'));

        return (bool) DB::scalar(<<<SQL
            SELECT EXISTS (SELECT 1 FROM family_members d WHERE d.family_group_id = ? AND d.member_role = 'dependant' AND d.left_at IS NULL)
               AND NOT EXISTS (
                   SELECT 1 FROM family_members o
                   WHERE o.family_group_id = ? AND o.left_at IS NULL AND o.member_role IN ('holder', 'adult')
                     AND o.person_id NOT IN ({$gone}) AND {$keeps}
               )
            SQL, [$groupId, $groupId, ...$personIds]);
    }

    /**
     * This live row of an adult can keep the dependants of its family now.
     *
     * @param  literal-string  $member  the alias of `family_members`, written in this class
     * @return literal-string
     */
    private static function keeps(string $member): string
    {
        $open = SwitchedOff::openSql('k_person');

        return <<<SQL
            ({$member}.can_manage_dependants AND EXISTS (
                SELECT 1 FROM persons k_person
                JOIN users k_user ON k_user.id = k_person.user_id
                WHERE k_person.id = {$member}.person_id AND k_user.status = 'active' AND {$open}
                  AND NOT EXISTS (
                      SELECT 1 FROM phone_change_requests k_move
                      WHERE k_move.user_id = k_user.id AND k_move.method = 'support_check' AND k_move.status IN ('pending', 'verified')
                  )
            ))
            SQL;
    }
}
