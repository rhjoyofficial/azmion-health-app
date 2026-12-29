<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\FormerFamily;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Accounts\Support\SwitchedOff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The access question of PersonAccess as it was before the speed package (b6a3a83f), word for word: ONE statement that also asks who
 * managed a removed person. Only for PersonAccessSameAnswerTest, which compares the two. When the rule itself changes, the change
 * goes into both, or this class and its test go away: never into this one alone.
 */
final class PersonAccessBefore
{
    /** @var array<string, array{user_id: ?string, deleted_at: ?string, erased_at: ?string, off: bool, manages: bool, manages_removed: bool, caregiver: list<string>, shared: list<string>}|null> */
    private array $facts = [];

    public function __construct(private readonly Clock $clock, private readonly SettingsService $settings) {}

    public function basis(User $viewer, string $personId, Scope $scope, ?string $itemId = null): ?PersonBasis
    {
        $facts = $this->facts($viewer, $personId);
        if ($facts === null || $facts['erased_at'] !== null) {
            return null;
        }
        if ($facts['deleted_at'] !== null) {
            return $scope === Scope::RemovedRecord && ! $facts['off'] && $facts['manages_removed'] && $this->insideRestoreWindow($facts['deleted_at'])
                ? PersonBasis::FamilyManager
                : null;
        }
        if ($facts['off']) {
            return $scope === Scope::SwitchedOffRecord && $facts['user_id'] === null && $facts['manages'] ? PersonBasis::FamilyManager : null;
        }
        if ($scope === Scope::RemovedRecord || $scope === Scope::SwitchedOffRecord) {
            return null;
        }
        if ($facts['user_id'] === $viewer->id) {
            return PersonBasis::Own;
        }
        if ($facts['manages']) {
            return PersonBasis::FamilyManager;
        }
        if ($scope === Scope::Manage) {
            return null;
        }
        $key = self::grantKey($scope->value, $scope === Scope::VaultItem ? $itemId : null);

        return match (true) {
            in_array($key, $facts['caregiver'], true) => PersonBasis::Caregiver,
            in_array($key, $facts['shared'], true) => PersonBasis::Shared,
            default => null,
        };
    }

    public function anyBasis(User $viewer, string $personId): ?PersonBasis
    {
        $facts = $this->facts($viewer, $personId);
        if ($facts === null || $facts['erased_at'] !== null || $facts['deleted_at'] !== null || $facts['off']) {
            return null;
        }

        return match (true) {
            $facts['user_id'] === $viewer->id => PersonBasis::Own,
            $facts['manages'] => PersonBasis::FamilyManager,
            $facts['caregiver'] !== [] => PersonBasis::Caregiver,
            $facts['shared'] !== [] => PersonBasis::Shared,
            default => null,
        };
    }

    private static function grantKey(string $scope, ?string $itemId): string
    {
        return $scope.':'.($itemId === null ? '' : strtolower($itemId));
    }

    private function insideRestoreWindow(string $deletedAt): bool
    {
        $days = $this->settings->int('accounts.dependant_restore_days');

        return CarbonImmutable::parse($deletedAt)->utc()->addDays($days)->greaterThan($this->clock->now());
    }

    private function facts(User $viewer, string $personId): ?array
    {
        if (! Str::isUuid($personId)) {
            return null;
        }
        $memo = $viewer->id.'|'.strtolower($personId);
        if (array_key_exists($memo, $this->facts)) {
            return $this->facts[$memo];
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');

        // Who managed the family at the removal and manages it today; basis() adds the restore window (decision 49).
        $removed = FormerFamily::sql('p.id', ':viewer2');

        $off = SwitchedOff::sql('p.id');

        $row = DB::selectOne(<<<SQL
            SELECT p.user_id, p.deleted_at, p.erased_at, {$off} AS off,
                EXISTS (SELECT 1 FROM users vu WHERE vu.id = :viewer8 AND vu.status = 'active') AS viewer_active,
                EXISTS (
                    SELECT 1 FROM family_members d
                    JOIN family_members m ON m.family_group_id = d.family_group_id
                    JOIN persons mp ON mp.id = m.person_id
                    WHERE d.person_id = p.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                      AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants
                      AND mp.user_id = :viewer1 AND mp.erased_at IS NULL
                ) AS manages,
                (p.deleted_at IS NOT NULL AND {$removed}) AS manages_removed,
                ARRAY(
                    SELECT g.scope || ':' || coalesce(g.item_id::text, '')
                    FROM access_grants g
                    JOIN caregiver_links l ON l.id = g.caregiver_link_id
                    WHERE g.person_id = p.id AND g.source = 'caregiver_link' AND g.grantee_type = 'user'
                      AND g.grantee_id = :viewer3 AND g.revoked_at IS NULL AND g.valid_from <= :now1
                      AND (g.valid_until IS NULL OR g.valid_until > :now2)
                      AND l.person_id = p.id AND l.caregiver_user_id = :viewer4 AND l.status = 'active'
                      AND (l.valid_until IS NULL OR l.valid_until > :now3)
                ) AS caregiver,
                ARRAY(
                    SELECT g.scope || ':' || coalesce(g.item_id::text, '')
                    FROM access_grants g
                    WHERE g.person_id = p.id AND g.revoked_at IS NULL AND g.valid_from <= :now4
                      AND (g.valid_until IS NULL OR g.valid_until > :now5)
                      AND (
                        (g.source = 'family_share' AND g.grantee_type = 'user' AND g.grantee_id = :viewer5
                         AND EXISTS (
                            SELECT 1 FROM family_members vm
                            JOIN persons vp ON vp.id = vm.person_id
                            JOIN family_members pm ON pm.family_group_id = vm.family_group_id
                            WHERE vp.user_id = :viewer6 AND vp.erased_at IS NULL AND vp.deleted_at IS NULL
                              AND vm.member_role IN ('holder', 'adult') AND vm.left_at IS NULL
                              AND pm.person_id = p.id AND pm.left_at IS NULL
                         ))
                        OR (g.source = 'doctor_share' AND g.grantee_type = 'doctor'
                            AND g.grantee_id IN (SELECT dr.id FROM doctors dr WHERE dr.user_id = :viewer7))
                      )
                ) AS shared
            FROM persons p
            WHERE p.id = :person
            SQL, [
            'viewer1' => $viewer->id, 'viewer2' => $viewer->id, 'viewer3' => $viewer->id, 'viewer4' => $viewer->id,
            'viewer5' => $viewer->id, 'viewer6' => $viewer->id, 'viewer7' => $viewer->id, 'viewer8' => $viewer->id,
            'now1' => $now, 'now2' => $now, 'now3' => $now, 'now4' => $now, 'now5' => $now,
            'person' => $personId,
        ]);

        $active = $row !== null && (bool) $row->viewer_active;

        return $this->facts[$memo] = $row === null ? null : [
            'user_id' => $row->user_id === null ? null : (string) $row->user_id,
            'deleted_at' => $row->deleted_at === null ? null : (string) $row->deleted_at,
            'erased_at' => $row->erased_at === null ? null : (string) $row->erased_at,
            'off' => (bool) $row->off,
            'manages' => $active && (bool) $row->manages,
            'manages_removed' => $active && (bool) $row->manages_removed,
            'caregiver' => $active ? self::textArray($row->caregiver) : [],
            'shared' => $active ? self::textArray($row->shared) : [],
        ];
    }

    private static function textArray(mixed $value): array
    {
        $text = trim((string) $value, '{}');

        return $text === '' ? [] : array_map(fn (string $v): string => trim($v, '"'), explode(',', $text));
    }
}
