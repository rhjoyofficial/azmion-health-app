<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Every person that somebody may stand by, in one question: the sieve before PersonAccess::standsBy(), for a page with many rows. It looks
 * at no date and no state of a family or a link, so it names too many and never too few, and it is no permission to see anybody. A share
 * that was taken back counts for neither of the two; saying so here lets the index of the shares answer (a doctor may have thousands).
 */
final class PersonsNear
{
    /** @return list<string> ids of the persons that one of this human's logins (the same phone number) ever had to do with */
    public function of(User $user): array
    {
        return array_column(DB::select(<<<'SQL'
            WITH mine AS (
                SELECT u.id FROM users u WHERE u.id = ? OR u.phone_hash = (SELECT me.phone_hash FROM users me WHERE me.id = ?)
            )
            SELECT p.id FROM persons p WHERE p.user_id IN (SELECT id FROM mine)
            UNION SELECT other.person_id FROM family_members me JOIN persons mp ON mp.id = me.person_id
                JOIN family_members other ON other.family_group_id = me.family_group_id WHERE mp.user_id IN (SELECT id FROM mine)
            UNION SELECT g.person_id FROM access_grants g
                WHERE g.revoked_at IS NULL AND g.grantee_type = 'user' AND g.grantee_id IN (SELECT id FROM mine)
            UNION SELECT g.person_id FROM access_grants g
                WHERE g.revoked_at IS NULL AND g.grantee_type = 'doctor' AND g.grantee_id IN (SELECT d.id FROM doctors d WHERE d.user_id IN (SELECT id FROM mine))
            SQL, [$user->id, $user->id]), 'id');
    }
}
