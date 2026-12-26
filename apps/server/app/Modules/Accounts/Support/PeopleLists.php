<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The list reads of families, caregiver links and the people a viewer may open: the one place besides PersonAccess, the
 * writing Actions and the data sections that queries `family_members`, `caregiver_links` and `access_grants`
 * (plan-WP-08 decision 3), with DoctorShares for the shares with doctors. It lists; it never decides: what a listed person
 * may be used for is PersonAccess's answer.
 */
final class PeopleLists
{
    /** What own and family_manager hold: every scope that is not a single item, a removed or a switched-off record. */
    private const array ALL_SCOPES = [
        'profile', 'bookings', 'consults', 'consult_on_behalf', 'prescriptions', 'vault_all', 'payments', 'recordings', 'act_for', 'manage',
    ];

    /** The picker is no list to page through: more people than this are found on the family and caregiver pages. */
    private const int PICKER_MAX = 100;

    /** The user (one placeholder) is a live holder or managing adult of the family this person is a dependant of. */
    private const string MANAGES = <<<'SQL'
        EXISTS (
            SELECT 1 FROM family_members d
            JOIN family_members m ON m.family_group_id = d.family_group_id
            JOIN persons mp ON mp.id = m.person_id
            WHERE d.person_id = persons.id AND d.member_role = 'dependant' AND d.left_at IS NULL
              AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants AND mp.user_id = ?
        )
        SQL;

    public function __construct(private readonly Clock $clock) {}

    /**
     * The people the viewer answers for (Scope::Manage): the own person first, then the dependants, by name; without
     * `accounts.acting_for.use` the own person alone, as in people().
     *
     * @return list<array{personId: string, name: string}>
     */
    public function managed(User $viewer, int $limit): array
    {
        $actsForOthers = Gate::forUser($viewer)->allows(AccountPermissions::ACTING_FOR);

        return array_values(Person::query()->open()
            ->where(fn ($people) => $people->where('user_id', $viewer->id)
                ->when($actsForOthers, fn ($people) => $people->orWhereRaw(self::MANAGES, [$viewer->id])))
            ->orderByRaw('(user_id IS NOT DISTINCT FROM ?) DESC', [$viewer->id])->orderBy('display_name')->orderBy('id')->limit($limit)
            ->get(['id', 'display_name'])->map(fn (Person $person): array => ['personId' => $person->id, 'name' => $person->display_name])->all());
    }

    /**
     * GET /profiles (spec/05): the own person first, then the dependants the viewer manages and the people they care for,
     * by name, one page at a time and in one query for the rows. Someone without `accounts.acting_for.use` opens nobody
     * else's record, so the list is the own person alone (decision 4; review RW8AF, F6).
     *
     * @return Paginated<array{id: string, name: string, basis: string, scopes: list<string>}>
     */
    public function people(User $viewer, ListQuery $list): Paginated
    {
        return $list->defaultSort('display_name')->pages($this->peopleOf($viewer))->through(fn (Person $person): array => self::personRow($viewer, $person));
    }

    /**
     * The same people for the picker of the home page (decision 2), by name after the own person. The relation of a
     * dependant stands there for whoever added them alone (RelationWord).
     *
     * @return list<array{personId: string, name: string, kind: string, relationship: string|null}> kind: self, dependant or cared_for
     */
    public function pickable(User $viewer): array
    {
        $rows = $this->peopleOf($viewer)
            ->selectRaw("CASE WHEN persons.created_by = ? THEN (SELECT d.relationship FROM family_members d WHERE d.person_id = persons.id
                AND d.member_role = 'dependant' AND d.left_at IS NULL ORDER BY d.joined_at, d.id LIMIT 1) END AS relationship", [$viewer->id])
            ->orderBy('display_name')->orderBy('id')->limit(self::PICKER_MAX)->get();

        // The pick asks for `profile` (routes/web.php). It comes with every link, but a returned number may take it back alone.
        $refused = fn (Person $person): bool => self::basisOf($viewer, $person) === PersonBasis::Caregiver
            && ! in_array(Scope::Profile->value, explode(',', (string) $person->getAttribute('caregiver_scopes')), true);

        return array_values($rows->reject($refused)->map(function (Person $person) use ($viewer): array {
            $kind = match (self::basisOf($viewer, $person)) {
                PersonBasis::Own => 'self',
                PersonBasis::FamilyManager => 'dependant',
                default => 'cared_for',
            };
            $relationship = $person->getAttribute('relationship');

            return [
                'personId' => $person->id, 'name' => $person->display_name, 'kind' => $kind,
                'relationship' => $kind === 'dependant' && is_string($relationship) ? $relationship : null,
            ];
        })->all());
    }

    /** @return Builder<Person> the people of people(), each with `manages` and `caregiver_scopes`, the own person first */
    private function peopleOf(User $viewer): Builder
    {
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $manages = self::MANAGES;
        $scopes = <<<'SQL'
            (SELECT string_agg(DISTINCT g.scope, ',' ORDER BY g.scope) FROM access_grants g
                JOIN caregiver_links l ON l.id = g.caregiver_link_id
                WHERE g.person_id = persons.id AND g.source = 'caregiver_link' AND g.grantee_type = 'user' AND g.grantee_id = ?
                  AND g.revoked_at IS NULL AND g.valid_from <= ? AND (g.valid_until IS NULL OR g.valid_until > ?)
                  AND l.caregiver_user_id = ? AND l.status = 'active' AND (l.valid_until IS NULL OR l.valid_until > ?))
            SQL;
        $scopeValues = [$viewer->id, $now, $now, $viewer->id, $now];

        $actsForOthers = Gate::forUser($viewer)->allows(AccountPermissions::ACTING_FOR);

        return Person::query()->select('persons.*')
            ->selectRaw("{$manages} AS manages", [$viewer->id])
            ->selectRaw("{$scopes} AS caregiver_scopes", $scopeValues)
            ->open()
            ->where(fn ($people) => $people->where('user_id', $viewer->id)
                ->when($actsForOthers, fn ($people) => $people->orWhereRaw($manages, [$viewer->id])->orWhereRaw("{$scopes} IS NOT NULL", $scopeValues)))
            ->orderByRaw('(user_id IS NOT DISTINCT FROM ?) DESC', [$viewer->id]);
    }

    /** What the viewer is to a row of peopleOf(). */
    private static function basisOf(User $viewer, Person $person): PersonBasis
    {
        return match (true) {
            $person->user_id === $viewer->id => PersonBasis::Own,
            (bool) $person->getAttribute('manages') => PersonBasis::FamilyManager,
            default => PersonBasis::Caregiver,
        };
    }

    /** @return array{id: string, name: string, basis: string, scopes: list<string>} */
    private static function personRow(User $viewer, Person $person): array
    {
        $basis = self::basisOf($viewer, $person);

        return [
            'id' => $person->id,
            'name' => $person->display_name,
            'basis' => $basis->value,
            'scopes' => $basis === PersonBasis::Caregiver ? explode(',', (string) $person->getAttribute('caregiver_scopes')) : self::ALL_SCOPES,
        ];
    }

    /**
     * The member row of $person in a group the viewer is an active holder or adult of; the newest when there are more.
     * `relationship` only when the viewer wrote it (RelationWord).
     *
     * @return array{groupId: string, groupName: string, role: string, relationship: string|null, joinedAt: string}|null
     */
    public function commonMembership(User $viewer, Person $person): ?array
    {
        $row = DB::table('family_members as pm')->join('family_groups as g', 'g.id', '=', 'pm.family_group_id')
            ->join('family_members as vm', 'vm.family_group_id', '=', 'pm.family_group_id')
            ->join('persons as vp', 'vp.id', '=', 'vm.person_id')->join('persons as pp', 'pp.id', '=', 'pm.person_id')
            ->where('pm.person_id', $person->id)->whereNull('pm.left_at')
            ->where('vp.user_id', $viewer->id)->whereNull('vm.left_at')->whereIn('vm.member_role', ['holder', 'adult'])
            ->orderByDesc('pm.joined_at')->orderByDesc('pm.id')
            ->selectRaw(...RelationWord::sql('pm', 'pp', $viewer->id))->addSelect(['g.id', 'g.name', 'pm.member_role', 'pm.joined_at'])->first();

        return $row === null ? null : [
            'groupId' => (string) $row->id, 'groupName' => (string) $row->name, 'role' => (string) $row->member_role,
            'relationship' => $row->relationship === null ? null : (string) $row->relationship, 'joinedAt' => self::iso($row->joined_at),
        ];
    }

    /**
     * Which of these people the viewer may open the page of (Scope::Profile, decision 48) or the health records of
     * (Scope::VaultAll), in one query: the own person, a managed dependant, a person cared for whose link gives the scope, an
     * adult who shares it in a common group. All but the own one need the permission PersonGuard asks for. The page asks
     * again; this only decides whether a list shows a link.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    public function openable(User $viewer, array $personIds, Scope $scope = Scope::Profile): array
    {
        if ($personIds === []) {
            return [];
        }
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        $marks = implode(',', array_fill(0, count($personIds), '?'));
        $open = SwitchedOff::openSql('p');
        $rows = DB::select(<<<SQL
            SELECT p.id FROM persons p
            WHERE p.id IN ({$marks}) AND {$open} AND (
                p.user_id = ?
                OR (?::boolean AND (EXISTS (SELECT 1 FROM family_members d
                    JOIN family_members m ON m.family_group_id = d.family_group_id
                    JOIN persons mp ON mp.id = m.person_id
                    WHERE d.person_id = p.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                      AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants AND mp.user_id = ?)
                OR EXISTS (SELECT 1 FROM access_grants g
                    LEFT JOIN caregiver_links l ON l.id = g.caregiver_link_id
                    WHERE g.person_id = p.id AND g.scope = ? AND g.grantee_type = 'user' AND g.grantee_id = ?
                      AND g.revoked_at IS NULL AND g.valid_from <= ? AND (g.valid_until IS NULL OR g.valid_until > ?)
                      AND ((g.source = 'caregiver_link' AND l.status = 'active' AND (l.valid_until IS NULL OR l.valid_until > ?))
                        OR (g.source = 'family_share' AND EXISTS (SELECT 1 FROM family_members vm
                            JOIN persons vp ON vp.id = vm.person_id
                            JOIN family_members pm ON pm.family_group_id = vm.family_group_id
                            WHERE vp.user_id = ? AND vm.member_role IN ('holder', 'adult') AND vm.left_at IS NULL
                              AND pm.person_id = p.id AND pm.left_at IS NULL)))))))
            SQL, [...$personIds, $viewer->id, PersonGuard::mayActForOthers($viewer) ? 'true' : 'false', $viewer->id, $scope->value, $viewer->id, $now, $now, $now, $viewer->id]);

        return array_values(array_map(fn (object $row): string => (string) data_get($row, 'id'), $rows));
    }

    /** A timestamptz of the query builder as the ISO 8601 text the pages take. */
    public static function iso(mixed $at): string
    {
        return ($at instanceof CarbonImmutable ? $at : CarbonImmutable::parse((string) $at))->utc()->toIso8601ZuluString();
    }
}
