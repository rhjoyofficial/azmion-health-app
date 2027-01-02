<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Core\Database\Casts\PgArray;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one class that decides who may touch whose data (plan-WP-08 decision 3, Risks 1). One indexed query per
 * (viewer, person) per request reads every fact the thirteen scopes need, and about a removed person a second one says
 * who managed them at the removal; the facts are memoised for the request only
 * (the class is bound with `scoped()`, so a queue worker never carries them into its next job), and nothing is cached
 * across requests, so a revoke applies on the next request. Time is the Clock's, so a passed `valid_until` or restore
 * window ends access at read time; the hourly jobs only tidy up.
 *
 * - own: the person row is the viewer's own, not erased or removed; every scope but removed_record and switched_off_record.
 * - family_manager: an ACTIVE dependant of a group where the viewer's own person is an active holder or adult with
 *   can_manage_dependants (RL-04); every scope but those two. Inside the restore window of a removed dependant
 *   (decision 49) those of them who also managed it at the removal hold removed_record and nothing else (FormerFamily).
 * - caregiver: an active link (person, viewer) whose valid_until is NULL or future, AND a live grant of that link for
 *   exactly the scope asked (RL-05). No scope implies another; manage is never a caregiver's.
 * - shared: a live family_share grant for the scope while the two still share a family (the viewer an active holder or
 *   adult of a group where the person is an active member, their own profile not removed), or a live doctor_share of the
 *   viewer's own doctor row.
 * - assisted: a health worker of our staff while their session with the person is open (plan-WP-24 decision 23, RL-06), for the scopes
 *   `bookings`, `payments` and, of the profile, name, age and sex. Never for themselves or anybody near them. The guard of the patient's
 *   pages says no to it (PersonGuard); only the pages of the health worker ask for it by name.
 * - a switched-off person (CR-28, decision 51) answers null to everybody, the person included, for every scope but one: a
 *   manager of a live dependant holds switched_off_record, to see the request with its date and to keep the record.
 * - an account that is locked or closed holds nothing but its own record (the way back of CR-28): a request is stopped long
 *   before this class, a job or a notice that asks here is not.
 * - otherwise null; erased and removed persons answer null to everyone (removed_record aside).
 *
 * It also answers the two Core questions (bound in AccountsServiceProvider): acting for is family_manager or caregiver,
 * a share is shared or caregiver. Both turn the scope string into a Scope first, so `*` or a scope built from parts is
 * refused here, not only in BasePolicy (independent check of the base, finding D-1).
 */
final class PersonAccess implements ActingForResolver, ShareResolver
{
    /** Display identity: what `profile` means and nothing else (decision 48). */
    public const array FIELDS_DISPLAY = ['display_name', 'age', 'sex'];

    /** Read by a caregiver only with act_for, never under a share (decision 48). */
    public const array FIELDS_LOCALE_AREA = ['preferred_language', 'upazila_id'];

    /** Read by a caregiver or a share only under prescriptions or consults (decision 48). */
    public const array FIELDS_HEALTH = ['blood_group', 'allergies', 'conditions'];

    /** Every field group in page order: own and family_manager read all of them. */
    public const array FIELDS_ALL = [
        'display_name', 'age', 'sex', 'birth_date', 'preferred_language', 'upazila_id', 'blood_group', 'allergies',
        'conditions', 'nid', 'address', 'completeness_pct', 'missing_fields',
    ];

    /** What own and family_manager may edit (age and completeness are computed). */
    public const array FIELDS_EDIT = [
        'display_name', 'birth_date', 'sex', 'preferred_language', 'upazila_id', 'blood_group', 'allergies', 'conditions',
        'nid', 'address',
    ];

    /** All that a session of a health worker opens. */
    private const array SCOPES_ASSISTED = [Scope::Profile, Scope::Bookings, Scope::Payments];

    /** The right a health worker must still hold at every request, not only when the session was opened. */
    private const string HELPER_KEY = 'accounts.assist.lookup_phone';

    /** So many pairs readAhead() asks for in one statement. */
    private const int AT_ONCE = 500;

    /** @var array<string, array{user_id: ?string, deleted_at: ?string, erased_at: ?string, off: bool, manages: bool, manages_removed: bool, caregiver: list<string>, shared: list<string>, side: bool, only_shared: bool, session: bool}|null> */
    private array $facts = [];

    /** @var array<string, bool> what helps() has read, by viewer and person */
    private array $sessions = [];

    public function __construct(
        private readonly Clock $clock,
        private readonly PersonsNear $near,
        private readonly SettingsService $settings,
        private readonly AuditContext $context,
    ) {}

    /** The basis of $viewer on the person for $scope, or null. A plain read: it writes nothing into the audit context. */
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
            in_array($scope, self::SCOPES_ASSISTED, true) && $facts['session'] && $this->helps($viewer, $personId) => PersonBasis::Assisted,
            default => null,
        };
    }

    /**
     * Why $viewer may touch anything of this person at all, whatever the scope, or null: the question of PrivacyFilter
     * (decision 18). It opens nothing: each read still asks for its own scope. A plain read, as basis().
     */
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
            $facts['session'] && $this->helps($viewer, $personId) => PersonBasis::Assisted,
            default => null,
        };
    }

    /**
     * Does this login stand on the side of this person: its own record, a child it manages, somebody it cares for with whatever scope, or
     * anything shared with it? Asked where nobody may decide for their own side (Payments\Support\TwoPeople), and it opens nothing. So it
     * says yes where basis() and anyBasis() say no: for a login that is locked or closed, for a person who is switched off, and for a
     * child that was removed from the family this login manages. Every yes of those two is a yes here: whoever helps a patient as a health
     * worker stands beside them too while the session is open, whatever the hour.
     */
    public function standsBy(User $viewer, string $personId): bool
    {
        $facts = $this->facts($viewer, $personId);
        if ($facts === null) {
            return false;
        }

        return $facts['user_id'] === $viewer->id || $facts['side'] || $facts['session']
            || ($facts['deleted_at'] !== null && (bool) DB::scalar('SELECT '.FormerFamily::sql(':person', ':viewer'), ['person' => $personId, 'viewer' => $viewer->id]));
    }

    /**
     * The same for whoever must not be kept away from a patient in danger: is this login family, a caregiver or a helper of this person?
     * A paper shown to them as a doctor makes nobody family. Whatever a family shares among itself does.
     */
    public function isFamilyOf(User $viewer, string $personId): bool
    {
        if (! $this->standsBy($viewer, $personId)) {
            return false;
        }
        $facts = $this->facts($viewer, $personId);

        return $facts === null || ! $facts['only_shared']
            || DB::table('access_grants')->where('person_id', $personId)->where('source', 'family_share')->where('grantee_type', 'user')->where('grantee_id', $viewer->id)
                ->whereNull('revoked_at')->where('valid_from', '<=', $this->clock->now())
                ->where(fn ($ends) => $ends->whereNull('valid_until')->orWhere('valid_until', '>', $this->clock->now()))->exists();
    }

    /**
     * The deciding answer (decision 19): as basis(), and a yes as family_manager, caregiver or health worker writes the person into
     * the request's AuditContext, so every audit row of the request carries acting_for_person_id. One request acts for
     * one person: a second, different one is a bug and throws.
     */
    public function allows(User $viewer, string $personId, Scope $scope, ?string $itemId = null): ?PersonBasis
    {
        $basis = $this->basis($viewer, $personId, $scope, $itemId);
        if (in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver, PersonBasis::Assisted], true)) {
            $current = $this->context->actingForPersonId();
            if ($current !== null && $current !== strtolower($personId)) {
                throw new LogicException('one request acts for one person only');
            }
            $this->context->setActingForPersonId($personId);
        }

        return $basis;
    }

    /** The basis, or 404 (never 403; spec/03 principle 4) when there is none. */
    public function authorize(User $viewer, string $personId, Scope $scope, ?string $itemId = null): PersonBasis
    {
        return $this->allows($viewer, $personId, $scope, $itemId) ?? throw new NotFoundHttpException;
    }

    /** Drops what this request has read: PersonGuard::lock() asks again once no family change can come in between. */
    public function forget(): void
    {
        $this->facts = [];
        $this->sessions = [];
    }

    /** ActingForResolver: family_manager or caregiver for exactly this scope. A scope that is not a Scope is no. */
    public function actsFor(User $user, string $personId, string $scope): bool
    {
        $known = Scope::tryFrom($scope);
        if ($known === null) {
            return false;
        }
        $basis = $this->allows($user, $personId, $known);

        return $basis === PersonBasis::FamilyManager || $basis === PersonBasis::Caregiver;
    }

    /** ShareResolver: shared, or caregiver with this scope; with $itemId the grant must name that item. */
    public function hasShare(User $user, string $personId, string $scope, ?string $itemId = null): bool
    {
        $known = Scope::tryFrom($scope);
        if ($known === null) {
            return false;
        }
        $basis = $this->allows($user, $personId, $known, $itemId);

        return $basis === PersonBasis::Shared || $basis === PersonBasis::Caregiver;
    }

    /**
     * The profile fields $viewer may read on the person (decision 48), in page order.
     *
     * @return list<string>
     */
    public function readableFields(User $viewer, string $personId): array
    {
        $profile = $this->basis($viewer, $personId, Scope::Profile);
        if ($profile === PersonBasis::Own || $profile === PersonBasis::FamilyManager) {
            return self::FIELDS_ALL;
        }
        $fields = [];
        if ($profile !== null) {
            $fields = self::FIELDS_DISPLAY;
        }
        if ($this->basis($viewer, $personId, Scope::ActFor) === PersonBasis::Caregiver) {
            $fields = [...$fields, ...self::FIELDS_LOCALE_AREA];
        }
        if ($this->basis($viewer, $personId, Scope::Prescriptions) !== null || $this->basis($viewer, $personId, Scope::Consults) !== null) {
            $fields = [...$fields, ...self::FIELDS_HEALTH];
        }

        return $fields;
    }

    /**
     * The profile fields $viewer may edit on the person (decision 48).
     *
     * @return list<string>
     */
    public function editableFields(User $viewer, string $personId): array
    {
        $manage = $this->basis($viewer, $personId, Scope::Manage);
        if ($manage === PersonBasis::Own || $manage === PersonBasis::FamilyManager) {
            return self::FIELDS_EDIT;
        }

        return $this->basis($viewer, $personId, Scope::ActFor) === PersonBasis::Caregiver ? self::FIELDS_LOCALE_AREA : [];
    }

    /** The access-log basis of a read under an Accounts basis (decision 19). */
    public static function accessBasis(PersonBasis $basis): AccessBasis
    {
        return match ($basis) {
            PersonBasis::Own => AccessBasis::Own,
            PersonBasis::FamilyManager, PersonBasis::Caregiver, PersonBasis::Assisted => AccessBasis::ActingFor,
            PersonBasis::Shared => AccessBasis::Share,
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

    /**
     * Does the open session that facts() has seen open anything now? A statement of its own, only when there is a session, so nobody else
     * pays for it. It asks for itself everything a yes needs, as managedAtTheRemoval() does: the session, its hour, the login and its
     * right, a person who can be shown. Then a second one, which can only turn the yes into a no: nobody helps themselves or anybody near
     * them, through whichever login of the same number.
     */
    private function helps(User $viewer, string $personId): bool
    {
        $memo = $viewer->id.'|'.strtolower($personId);
        if (isset($this->sessions[$memo])) {
            return $this->sessions[$memo];
        }
        $shown = SwitchedOff::openSql('p');
        $may = (bool) DB::scalar(<<<SQL
            SELECT EXISTS (
                SELECT 1 FROM assist_sessions s JOIN users w ON w.id = s.health_worker_user_id JOIN persons p ON p.id = s.person_id
                WHERE s.health_worker_user_id = :viewer AND s.person_id = :person AND s.status = 'open' AND s.expires_at > :now
                  AND w.status = 'active' AND w.account_kind = 'staff' AND {$shown} AND EXISTS (
                      SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id = ur.role_id JOIN permissions k ON k.id = rp.permission_id
                      WHERE ur.user_id = w.id AND ur.revoked_at IS NULL AND k.key = :key
                  )
            )
            SQL, ['now' => $this->clock->now()->format('Y-m-d H:i:s.uP'), 'key' => self::HELPER_KEY, 'viewer' => $viewer->id, 'person' => $personId]);

        return $this->sessions[$memo] = $may && ! in_array(strtolower($personId), $this->near->besidesHelping($viewer), true);
    }

    /**
     * Every fact the thirteen scopes need, in ONE query (a second one about a removed person), memoised for the request.
     *
     * @return array{user_id: ?string, deleted_at: ?string, erased_at: ?string, off: bool, manages: bool, manages_removed: bool, caregiver: list<string>, shared: list<string>, side: bool, only_shared: bool, session: bool}|null
     */
    private function facts(User $viewer, string $personId): ?array
    {
        if (! Str::isUuid($personId)) {
            return null;
        }
        $memo = $viewer->id.'|'.strtolower($personId);
        if (array_key_exists($memo, $this->facts)) {
            return $this->facts[$memo];
        }
        $row = DB::selectOne(
            'SELECT '.self::factsSql([1 => ':viewer1', ':viewer2', ':viewer3', ':viewer4', ':viewer5', ':viewer6', ':viewer7', ':viewer8']).' FROM persons p WHERE p.id = :person',
            ['person' => $personId, ...array_fill_keys(['viewer1', 'viewer2', 'viewer3', 'viewer4', 'viewer5', 'viewer6', 'viewer7', 'viewer8'], $viewer->id), ...$this->momentOfFacts()],
        );

        return $this->facts[$memo] = $row === null ? null : $this->factsOf($viewer->id, $personId, $row);
    }

    /**
     * The facts of many pairs at once, for a list that asks about each of them: one statement for each 500 pairs, any mix of
     * viewers and people. It only fills the memo, with the same SQL as facts(); basis() stays the one that decides. A pair whose
     * person is not there or was removed is not remembered: basis() asks for it singly, with the second statement of a removal.
     * What it read lives as long as the memo, so whoever works through many batches calls forget() between them.
     *
     * @param  list<array{0: string, 1: string}>  $pairs  viewer (user id) and person id
     */
    public function readAhead(array $pairs): void
    {
        $asked = [];
        foreach ($pairs as [$viewerId, $personId]) {
            if (Str::isUuid($viewerId) && Str::isUuid($personId)) {
                $asked[strtolower($viewerId).'|'.strtolower($personId)] = [strtolower($viewerId), strtolower($personId)];
            }
        }
        foreach (array_chunk($asked, self::AT_ONCE) as $some) {
            $rows = DB::select(
                'SELECT asked.viewer_id AS asked_viewer, asked.person_id AS asked_person, '.self::factsSql(array_fill(1, 8, 'asked.viewer_id'))
                .' FROM unnest(:viewers::uuid[], :people::uuid[]) AS asked (viewer_id, person_id) JOIN persons p ON p.id = asked.person_id WHERE p.deleted_at IS NULL',
                ['viewers' => PgArray::literal(array_column($some, 0)), 'people' => PgArray::literal(array_column($some, 1)), ...$this->momentOfFacts()],
            );
            foreach ($rows as $row) {
                $this->facts["{$row->asked_viewer}|{$row->asked_person}"] = $this->factsOf((string) $row->asked_viewer, (string) $row->asked_person, $row);
            }
        }
    }

    /**
     * What is read about a viewer and the person `p`, the one text for facts() and readAhead().
     *
     * @param  array<int, literal-string>  $viewer  the viewer at each of the eight places of the text: a placeholder of its own, or a column
     * @return literal-string
     */
    private static function factsSql(array $viewer): string
    {
        $off = SwitchedOff::sql('p.id');

        return <<<SQL
            p.user_id, p.deleted_at, p.erased_at, {$off} AS off,
                EXISTS (SELECT 1 FROM users vu WHERE vu.id = {$viewer[1]} AND vu.status = 'active') AS viewer_active,
                EXISTS (
                    SELECT 1 FROM family_members d
                    JOIN family_members m ON m.family_group_id = d.family_group_id
                    JOIN persons mp ON mp.id = m.person_id
                    WHERE d.person_id = p.id AND d.member_role = 'dependant' AND d.left_at IS NULL
                      AND m.member_role IN ('holder', 'adult') AND m.left_at IS NULL AND m.can_manage_dependants
                      AND mp.user_id = {$viewer[2]} AND mp.erased_at IS NULL
                ) AS manages,
                ARRAY(
                    SELECT g.scope || ':' || coalesce(g.item_id::text, '')
                    FROM access_grants g
                    JOIN caregiver_links l ON l.id = g.caregiver_link_id
                    WHERE g.person_id = p.id AND g.source = 'caregiver_link' AND g.grantee_type = 'user'
                      AND g.grantee_id = {$viewer[3]} AND g.revoked_at IS NULL AND g.valid_from <= :now1
                      AND (g.valid_until IS NULL OR g.valid_until > :now2)
                      AND l.person_id = p.id AND l.caregiver_user_id = {$viewer[4]} AND l.status = 'active'
                      AND (l.valid_until IS NULL OR l.valid_until > :now3)
                ) AS caregiver,
                ARRAY(
                    SELECT g.scope || ':' || coalesce(g.item_id::text, '')
                    FROM access_grants g
                    WHERE g.person_id = p.id AND g.revoked_at IS NULL AND g.valid_from <= :now4
                      AND (g.valid_until IS NULL OR g.valid_until > :now5)
                      AND (
                        (g.source = 'family_share' AND g.grantee_type = 'user' AND g.grantee_id = {$viewer[5]}
                         AND EXISTS (
                            SELECT 1 FROM family_members vm
                            JOIN persons vp ON vp.id = vm.person_id
                            JOIN family_members pm ON pm.family_group_id = vm.family_group_id
                            WHERE vp.user_id = {$viewer[6]} AND vp.erased_at IS NULL AND vp.deleted_at IS NULL
                              AND vm.member_role IN ('holder', 'adult') AND vm.left_at IS NULL
                              AND pm.person_id = p.id AND pm.left_at IS NULL
                         ))
                        OR (g.source = 'doctor_share' AND g.grantee_type = 'doctor'
                            AND g.grantee_id IN (SELECT dr.id FROM doctors dr WHERE dr.user_id = {$viewer[7]}))
                      )
                ) AS shared,
                EXISTS (SELECT 1 FROM assist_sessions s WHERE s.person_id = p.id AND s.status = 'open' AND s.health_worker_user_id = {$viewer[8]}) AS session
            SQL;
    }

    /** @return array<string, string> the moment a grant is asked for, once for each place in factsSql() */
    private function momentOfFacts(): array
    {
        return array_fill_keys(['now1', 'now2', 'now3', 'now4', 'now5'], $this->clock->now()->format('Y-m-d H:i:s.uP'));
    }

    /** @return array{user_id: ?string, deleted_at: ?string, erased_at: ?string, off: bool, manages: bool, manages_removed: bool, caregiver: list<string>, shared: list<string>, side: bool, only_shared: bool, session: bool} */
    private function factsOf(string $viewerId, string $personId, stdClass $row): array
    {
        $active = (bool) $row->viewer_active;

        $isLinked = (bool) $row->manages || self::textArray($row->caregiver) !== [];
        $isShared = self::textArray($row->shared) !== [];

        return [
            'user_id' => $row->user_id === null ? null : (string) $row->user_id,
            'deleted_at' => $row->deleted_at === null ? null : (string) $row->deleted_at,
            'erased_at' => $row->erased_at === null ? null : (string) $row->erased_at,
            'off' => (bool) $row->off,
            'manages' => $active && (bool) $row->manages,
            'manages_removed' => $active && $row->deleted_at !== null && $row->erased_at === null && $this->managedAtTheRemoval($viewerId, $personId),
            'caregiver' => $active ? self::textArray($row->caregiver) : [],
            'shared' => $active ? self::textArray($row->shared) : [],
            // Whatever the state of the login: standsBy() alone reads it.
            'side' => $isLinked || $isShared,
            'only_shared' => $isShared && ! $isLinked && $row->user_id !== $viewerId && ! $row->session && $row->deleted_at === null,
            // The same: an open session, whatever its hour and whoever may still use it. A yes for the patient's pages asks helps() too.
            'session' => (bool) $row->session,
        ];
    }

    /**
     * Who managed the family at the removal and manages it today; basis() adds the restore window (decision 49). A statement of its own,
     * for a removed person only: PostgreSQL plans a statement each time, and this part took two thirds of that for everybody (speed
     * package, 26 Dec 2026: 4.3 ms with it, 2.0 without).
     *
     * Somebody may commit between the two statements. So this one asks for itself everything a yes needs: removed and not erased,
     * managed then and now (FormerFamily), the login active, no accepted deletion of the person. A yes is therefore true at ONE
     * moment, that of this statement, and a change in between gives the answer of after it, or no. From the first statement comes
     * only what can turn a yes into a no, and the date of the removal for the restore window.
     */
    private function managedAtTheRemoval(string $viewerId, string $personId): bool
    {
        $managed = FormerFamily::sql(':person', ':viewer');
        $off = SwitchedOff::sql(':person2');

        return (bool) DB::scalar(
            "SELECT {$managed} AND EXISTS (SELECT 1 FROM users vu WHERE vu.id = :viewer2 AND vu.status = 'active') AND NOT {$off}",
            ['person' => $personId, 'viewer' => $viewerId, 'viewer2' => $viewerId, 'person2' => $personId],
        );
    }

    /**
     * A PostgreSQL text[] as PDO returns it ("{a:,b:x}"); the values hold no comma, brace or quote (scope words and uuids).
     *
     * @return list<string>
     */
    private static function textArray(mixed $value): array
    {
        $text = trim((string) $value, '{}');

        return $text === '' ? [] : array_map(fn (string $v): string => trim($v, '"'), explode(',', $text));
    }
}
