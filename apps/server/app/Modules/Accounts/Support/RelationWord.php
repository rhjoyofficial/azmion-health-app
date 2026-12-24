<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * The relation of a family member ("mother", "spouse") is one word, written by whoever invited or added them and true for
 * that person alone. So only they read it: everybody else gets null, and nobody turns the word round.
 * The writer of an adult is who sent the last invitation to this family they accepted; of anyone else (a dependant, or a
 * young person who stayed after the own-account move) who added the profile.
 */
final class RelationWord
{
    /**
     * `relationship` as this viewer may read it, for a query with the member row and its person under these aliases.
     *
     * @param  literal-string  $member
     * @param  literal-string  $person
     * @return array{0: literal-string, 1: list<string|null>} the SQL and its bindings
     */
    public static function sql(string $member, string $person, ?string $viewerId): array
    {
        return [<<<SQL
            CASE WHEN {$person}.user_id IS DISTINCT FROM ? AND coalesce(
                (SELECT ri.invited_by FROM account_invitations ri WHERE ri.kind = 'family_adult' AND ri.status = 'accepted'
                    AND ri.family_group_id = {$member}.family_group_id AND ri.accepted_user_id = {$person}.user_id
                    ORDER BY ri.responded_at DESC, ri.id DESC LIMIT 1),
                {$person}.created_by) = ? THEN {$member}.relationship END AS relationship
            SQL, [$viewerId, $viewerId]];
    }
}
