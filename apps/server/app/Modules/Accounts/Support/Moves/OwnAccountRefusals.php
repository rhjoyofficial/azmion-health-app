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
        $asked = [
            'person_identities' => 'person_id = :person',
            'person_allergies' => 'person_id = :person',
            'person_conditions' => 'person_id = :person',
            'privacy_rules' => 'person_id = :person OR hidden_from_user_id = :user',
            'caregiver_links' => 'person_id = :person OR caregiver_user_id = :user OR invited_by = :user',
            'access_grants' => 'person_id = :person OR grantee_id = :user OR granted_by = :user',
            'data_rights_requests' => 'person_id = :person OR requested_by = :user',
            'export_jobs' => 'person_id = :person OR requested_by = :user',
            'account_invitations' => 'person_id = :person OR invited_by = :user OR accepted_user_id = :user',
        ];
        foreach ($asked as $table => $where) {
            // Each name once a statement: PDO takes a named value only as often as it is bound.
            [$sql, $values] = [str_replace([':person', ':user'], ['?', '?'], $where), []];
            preg_match_all('/:(person|user)/', $where, $names);
            foreach ($names[1] as $name) {
                $values[] = $name === 'person' ? $personId : $userId;
            }
            if (DB::table($table)->whereRaw("({$sql})", $values)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * (d) Anything in another work package: a row in any column of the person-data map that names the person or the login,
     * whether that package's section is built or not. A column the database does not have counts as used.
     */
    private function isUsedElsewhere(string $personId, string $userId): bool
    {
        $columns = array_keys(array_filter($this->map->rows(), fn (array $row): bool => $row['subject'] === 'person' && $row['owner_wp'] !== 'WP-08'));
        if ($columns === []) {
            return false;
        }
        $marks = implode(',', array_fill(0, count($columns), '?'));
        $uuids = array_map(fn (object $row): string => (string) data_get($row, 'col'), DB::select("SELECT table_name || '.' || column_name AS col FROM information_schema.columns
            WHERE table_schema = current_schema() AND udt_name = 'uuid' AND table_name || '.' || column_name IN ({$marks})", $columns));
        if (array_diff($columns, $uuids) !== []) {
            return true;
        }
        $parts = array_map(function (string $column): string {
            [$table, $name] = explode('.', $column, 2);

            return "SELECT 1 AS used WHERE EXISTS (SELECT 1 FROM {$table} WHERE {$name} IN (?, ?))";
        }, $uuids);

        return DB::select(implode(' UNION ', $parts), array_merge(...array_fill(0, count($uuids), [$personId, $userId]))) !== [];
    }
}
