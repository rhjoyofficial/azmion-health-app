<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The list reads of families, caregiver links and the people a viewer may open: the one place besides PersonAccess, the
 * writing Actions and the data sections that queries `family_members`, `caregiver_links` and `access_grants`
 * (plan-WP-08 decision 3). It lists; it never decides: what a listed person may be used for is PersonAccess's answer.
 */
final class PeopleLists
{
    /** What own and family_manager hold: every scope that is not a single item or a removed record. */
    private const array ALL_SCOPES = [
        'profile', 'bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'payments', 'recordings', 'act_for', 'manage',
    ];

    public function __construct(private readonly Clock $clock) {}

    /**
     * GET /profiles (spec/05): the own person first, then the dependants the viewer manages and the people they care for,
     * by name, one page at a time and in one query for the rows.
     *
     * @return Paginated<array{id: string, name: string, basis: string, scopes: list<string>}>
     */
    public function people(User $viewer, ListQuery $list): Paginated
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $manages = <<<'SQL'
            EXISTS (
                SELECT 1 FROM family_members d
                JOIN family_members m ON m.family_group_id = d.family_group_id
                JOIN persons mp ON mp.id = m.person_id
                WHERE d.person_id = persons.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                  AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants AND mp.user_id = ?
            )
            SQL;
        $scopes = <<<'SQL'
            (SELECT string_agg(DISTINCT g.scope, ',' ORDER BY g.scope) FROM access_grants g
                JOIN caregiver_links l ON l.id = g.caregiver_link_id
                WHERE g.person_id = persons.id AND g.source = 'caregiver_link' AND g.grantee_type = 'user' AND g.grantee_id = ?
                  AND g.revoked_at IS NULL AND g.valid_from <= ? AND (g.valid_until IS NULL OR g.valid_until > ?)
                  AND l.caregiver_user_id = ? AND l.status = 'active' AND (l.valid_until IS NULL OR l.valid_until > ?))
            SQL;
        $scopeValues = [$viewer->id, $now, $now, $viewer->id, $now];

        $query = Person::query()->select('persons.*')
            ->selectRaw("{$manages} AS manages", [$viewer->id])
            ->selectRaw("{$scopes} AS caregiver_scopes", $scopeValues)
            ->whereNull('deleted_at')->whereNull('erased_at')
            ->where(fn ($people) => $people->where('user_id', $viewer->id)
                ->orWhereRaw($manages, [$viewer->id])
                ->orWhereRaw("{$scopes} IS NOT NULL", $scopeValues))
            ->orderByRaw('(user_id IS NOT DISTINCT FROM ?) DESC', [$viewer->id]);

        return $list->defaultSort('display_name')->pages($query)->through(fn (Person $person): array => self::personRow($viewer, $person));
    }

    /** @return array{id: string, name: string, basis: string, scopes: list<string>} */
    private static function personRow(User $viewer, Person $person): array
    {
        $basis = match (true) {
            $person->user_id === $viewer->id => PersonBasis::Own,
            (bool) $person->getAttribute('manages') => PersonBasis::FamilyManager,
            default => PersonBasis::Caregiver,
        };

        return [
            'id' => $person->id,
            'name' => $person->display_name,
            'basis' => $basis->value,
            'scopes' => $basis === PersonBasis::Caregiver ? explode(',', (string) $person->getAttribute('caregiver_scopes')) : self::ALL_SCOPES,
        ];
    }

    /**
     * The member row of $person in a group the viewer is an active holder or adult of; the newest when there are more.
     *
     * @return array{groupId: string, groupName: string, role: string, relationship: string|null, joinedAt: string}|null
     */
    public function commonMembership(User $viewer, Person $person): ?array
    {
        $row = DB::table('family_members as pm')->join('family_groups as g', 'g.id', '=', 'pm.family_group_id')
            ->join('family_members as vm', 'vm.family_group_id', '=', 'pm.family_group_id')
            ->join('persons as vp', 'vp.id', '=', 'vm.person_id')
            ->where('pm.person_id', $person->id)->whereNull('pm.left_at')
            ->where('vp.user_id', $viewer->id)->whereNull('vm.left_at')->whereIn('vm.member_role', ['holder', 'adult'])
            ->orderByDesc('pm.joined_at')->orderByDesc('pm.id')
            ->first(['g.id', 'g.name', 'pm.member_role', 'pm.relationship', 'pm.joined_at']);

        return $row === null ? null : [
            'groupId' => (string) $row->id, 'groupName' => (string) $row->name, 'role' => (string) $row->member_role,
            'relationship' => $row->relationship === null ? null : (string) $row->relationship, 'joinedAt' => self::iso($row->joined_at),
        ];
    }

    /** A timestamptz of the query builder as the ISO 8601 text the pages take. */
    public static function iso(mixed $at): string
    {
        return CarbonImmutable::parse((string) $at)->utc()->toIso8601ZuluString();
    }
}
