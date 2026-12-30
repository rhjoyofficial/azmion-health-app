<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Database\Casts\PgArray;
use Illuminate\Support\Facades\DB;

/**
 * Which of these logins are close to a patient or to whoever pays: the question of "a doctor now", which is never offered to a doctor who
 * is the payer, the patient or on their side (plan-WP-14, Interfaces). One statement for all doctors on duty.
 *
 * People are compared by login and by phone number, because a doctor may have a second login as a patient; a login that is locked or
 * closed counts too. Close is: the same person; the own record; anybody in one family with the patient or the payer, today or once;
 * somebody the login cares for, or whose papers were shared with it as a private person. It names too many rather than too few: whoever
 * is named gets no offer, and the next doctor does.
 *
 * A paper that was shared with somebody AS A DOCTOR makes nobody close. That is ordinary care, and that doctor may take the patient.
 */
final class BesideThem
{
    /**
     * @param  list<string>  $logins  the ones asked about
     * @param  list<string>  $payers  whoever booked and whoever paid
     * @return list<string> those of $logins that are close
     */
    public function among(array $logins, array $payers, string $personId): array
    {
        if ($logins === []) {
            return [];
        }

        return array_map(strval(...), array_column(DB::select(<<<'SQL'
            WITH mine AS (
                SELECT me.id AS asked, u.id AS login FROM users me JOIN users u ON u.id = me.id OR u.phone_hash = me.phone_hash WHERE me.id = ANY (?::uuid[])
            ), theirs AS (
                SELECT u.id FROM users p JOIN users u ON u.id = p.id OR u.phone_hash = p.phone_hash WHERE p.id = ANY (?::uuid[])
            ), people AS (
                SELECT ?::uuid AS id UNION SELECT p.id FROM persons p WHERE p.user_id IN (SELECT id FROM theirs)
            )
            SELECT DISTINCT m.asked AS id FROM mine m
             WHERE m.login IN (SELECT id FROM theirs)
                OR EXISTS (SELECT 1 FROM persons p WHERE p.user_id = m.login AND p.id IN (SELECT id FROM people))
                OR EXISTS (SELECT 1 FROM persons own JOIN family_members me ON me.person_id = own.id
                             JOIN family_members other ON other.family_group_id = me.family_group_id
                            WHERE own.user_id = m.login AND other.person_id IN (SELECT id FROM people))
                OR EXISTS (SELECT 1 FROM access_grants g
                            WHERE g.grantee_type = 'user' AND g.grantee_id = m.login AND g.revoked_at IS NULL AND g.person_id IN (SELECT id FROM people))
             ORDER BY 1
            SQL, [PgArray::literal($logins), PgArray::literal($payers), $personId]), 'id'));
    }
}
