<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support\Moves;

use App\Core\DataRights\PersonDataMap;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\BirthDate;
use App\Modules\Accounts\Support\DataRequests;
use App\Modules\Accounts\Support\LegalHolds;
use Illuminate\Support\Facades\DB;

/**
 * Why an own-account move may not be done (plan-WP-08 decision 38, conditions (a) to (g)), in ONE place and asked under the
 * locks of the accept. The merge cannot be undone and hands over a health record, so it is done only when the login that
 * answers is plainly the young person's own, just signed up and empty; every doubt is a no. The person who accepts and the
 * family read one sentence; the reason goes to the audit trail.
 *
 * That the starter may still start it, condition (h), and the wait are the accept's own: they end or delay the invitation.
 */
final class OwnAccountRefusals
{
    public function __construct(
        private readonly LegalHolds $holds,
        private readonly BirthDate $age,
        private readonly PersonDataMap $map,
    ) {}

    /** The person still has a dependant row that lives, in this family, and is neither removed nor erased nor somebody's login. */
    public static function isDependantOf(Person $child, string $groupId): bool
    {
        return $child->user_id === null && $child->deleted_at === null && $child->erased_at === null
            && FamilyMember::query()->where('person_id', $child->id)->where('family_group_id', $groupId)->where('member_role', 'dependant')->whereNull('left_at')->exists();
    }

    /** What stands against the START, which has no second login yet: the age and a deletion that lives. */
    public function ofStart(Person $child, Person $starter): ?string
    {
        return match (true) {
            ! $this->isAtTheAge($child) => 'not_at_the_age',
            $this->hasLiveDeletion($child->id, $starter->id) => 'deletion_open',
            default => null,
        };
    }

    /**
     * @param  Person  $child  the record that is handed over
     * @param  Person  $signUp  the profile the login $young got when it signed up
     */
    public function ofAccept(AccountInvitation $move, Person $child, Person $signUp, User $young, Person $starter): ?string
    {
        return match (true) {
            ! self::isDependantOf($child, (string) $move->family_group_id) => 'not_a_dependant',
            // A parent who typed their own number, and everybody who is or was somebody in a family.
            FamilyMember::query()->where('person_id', $signUp->id)->exists() => 'login_has_family',
            $child->birth_date === null || $signUp->birth_date === null || ! $child->birth_date->isSameDay($signUp->birth_date) => 'birth_date_differs',
            ! $this->isAtTheAge($child) => 'not_at_the_age',
            $this->isUsedHere($signUp->id, $young->id) => 'login_not_empty',
            $this->isUsedElsewhere($signUp->id, $young->id) => 'login_used_elsewhere',
            $this->holds->blocks($child->id) || $this->holds->blocks($signUp->id) => 'legal_hold',
            $this->hasLiveDeletion($child->id, $starter->id) => 'deletion_open',
            default => null,
        };
    }

    private function isAtTheAge(Person $child): bool
    {
        return $child->birth_date !== null && $this->age->hasOwnAccountAge($child->birth_date);
    }

    private function hasLiveDeletion(string ...$personIds): bool
    {
        return DataRightsRequest::query()->whereIn('person_id', $personIds)->where('type', 'deletion')->whereIn('status', DataRequests::LIVE)->exists();
    }

    /** (c) Anything in Accounts that the login or its profile wrote, was given or was asked for, also when it has ended. */
    private function isUsedHere(string $personId, string $userId): bool
    {
        // Each of them names the person in person_id; here, the columns that name a login.
        $asked = [
            'person_identities' => [],
            'person_allergies' => [],
            'person_conditions' => [],
            'privacy_rules' => ['hidden_from_user_id'],
            'caregiver_links' => ['caregiver_user_id', 'invited_by'],
            'access_grants' => ['grantee_id', 'granted_by'],
            'data_rights_requests' => ['requested_by'],
            'export_jobs' => ['requested_by'],
            'account_invitations' => ['invited_by', 'accepted_user_id'],
        ];
        foreach ($asked as $table => $logins) {
            $rows = DB::table($table)->where('person_id', $personId);
            foreach ($logins as $column) {
                $rows->orWhere($column, $userId);
            }
            if ($rows->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * (d) Anything in another work package: a row in any column of the person-data map that names the person or the login,
     * whether that package's section is built or not. A column that is no id, or that the database does not have, counts as used:
     * a merge cannot be undone. Words are passed over when a column beside them in the same table is asked here and so finds
     * their row: one that is never empty and is by itself a foreign key to `persons` or `users`, as the database says. Or when the map
     * names the columns that find their person (PersonDataMap::foundThrough) and every one of them is asked here, but for the number of
     * the login itself. A column that is kept with its row until the years of its rule are over (`keep_until_retention:`) is passed
     * over too, but only in the first of these two ways, never through other tables: the row stays as it is, and the column beside it
     * that names the person finds it, so nothing of anybody is missed. What somebody typed on a public page is not asked at all: it
     * says of nobody whose it is (PersonDataMap::TYPED_BY_HAND).
     */
    private function isUsedElsewhere(string $personId, string $userId): bool
    {
        $rows = array_filter(array_diff_key($this->map->rows(), array_flip(PersonDataMap::TYPED_BY_HAND)), fn (array $row): bool => $row['subject'] === 'person' && $row['owner_wp'] !== 'WP-08');
        if ($rows === []) {
            return false;
        }
        $columns = array_keys($rows);
        $marks = implode(',', array_fill(0, count($columns), '?'));
        $found = DB::select("SELECT c.relname || '.' || a.attname AS col, a.atttypid = 'uuid'::regtype AS is_id, a.attnotnull AND EXISTS (
                SELECT 1 FROM pg_constraint k WHERE k.contype = 'f' AND k.conrelid = c.oid AND k.conkey = ARRAY[a.attnum]
                AND k.confrelid IN ('persons'::regclass, 'users'::regclass)) AS leads
            FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
            WHERE c.relnamespace = current_schema()::regnamespace AND c.relkind IN ('r', 'p') AND c.relname || '.' || a.attname IN ({$marks})", $columns);
        $known = array_column($found, 'col');
        $uuids = array_column(array_filter($found, fn (object $column): bool => (bool) data_get($column, 'is_id')), 'col');
        $asked = array_map(fn (string $column): string => explode('.', $column, 2)[0],
            array_column(array_filter($found, fn (object $column): bool => (bool) data_get($column, 'leads')), 'col'));
        foreach (array_diff($columns, $uuids) as $column) {
            [$table, $name] = explode('.', $column, 2);
            $isKnown = in_array($column, $known, true);
            $isWords = $isKnown && $rows[$column]['erase'] === "anonymise:{$name}";
            $isKept = $isKnown && str_starts_with($rows[$column]['erase'], 'keep_until_retention:');
            $isBesideThem = in_array($table, $asked, true);
            // The number stays with the login through the move, and with it what waits for that number: nothing is lost.
            $through = array_diff($this->map->foundThrough($column), ['users.phone_hash']);
            $isFound = $isBesideThem || ($through !== [] && array_diff($through, $uuids) === []);
            if (! ($isWords && $isFound) && ! ($isKept && $isBesideThem)) {
                return true;
            }
        }
        $parts = array_map(function (string $column): string {
            [$table, $name] = explode('.', $column, 2);

            return "SELECT 1 AS used WHERE EXISTS (SELECT 1 FROM {$table} WHERE {$name} IN (?, ?))";
        }, $uuids);

        return DB::select(implode(' UNION ', $parts), array_merge(...array_fill(0, count($uuids), [$personId, $userId]))) !== [];
    }
}
