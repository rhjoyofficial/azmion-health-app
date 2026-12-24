<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\PermissionLookup;
use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Crypto\InviteCodeMac;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Actions\Caregivers\ChangeCaregiverScopes;
use App\Modules\Accounts\Actions\Caregivers\EndCaregiverLink;
use App\Modules\Accounts\Actions\Caregivers\InviteCaregiver;
use App\Modules\Accounts\Actions\Family\AddDependant;
use App\Modules\Accounts\Actions\Family\InviteFamilyAdult;
use App\Modules\Accounts\Actions\Family\LeaveFamily;
use App\Modules\Accounts\Actions\Family\RemoveFamilyAdult;
use App\Modules\Accounts\Actions\Family\TransferHolder;
use App\Modules\Accounts\Actions\Invitations\AcceptInvitation;
use App\Modules\Accounts\Actions\Invitations\CancelInvitation;
use App\Modules\Accounts\Actions\Invitations\DeclineInvitation;
use App\Modules\Accounts\Actions\Profile\AddAllergy;
use App\Modules\Accounts\Actions\Profile\AddCondition;
use App\Modules\Accounts\Actions\Profile\SaveIdentity;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Models\PersonAllergy;
use App\Modules\Accounts\Models\PersonCondition;
use App\Modules\Accounts\Models\PersonIdentity;
use App\Modules\Accounts\Support\AccountPermissions;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\Relationship;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Support\SecondStepLock;
use Carbon\CarbonImmutable;
use Database\Seeders\Accounts\ConsentDocumentSeeder;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\FactorsFixtures;
use Tests\Support\RaceTurn;

/*
 * The WP-08 races, one file (plan-WP-08 binding note 3). This first part is the schema half of step 1: every guard
 * of the nine migrations that two transactions could slip past, with two real connections that really COMMIT, at
 * READ COMMITTED and REPEATABLE READ. The pattern: B takes its snapshot first, A writes and commits, then B writes.
 * Exactly one of the two commits: at READ COMMITTED B waits on the lock or the unique key and then sees A's row; at
 * REPEATABLE READ it gets a serialization error or the unique violation. The Action races (accept once, cancel
 * against run, the download count, approvals, objections) come with their Actions in steps 2 and 3.
 *
 * Committed fixtures are made on connection A and removed after each test: every row from the marker on, as
 * raceCleanupSince does (copied, not called: that helper is defined in ConcurrencyTest.php, which a parallel process
 * may not have loaded). Helpers carry the prefix accountsRace (Pest helpers are global).
 */

const ACCOUNTS_RACE_LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

function accountsRacePdo(string $name): PDO
{
    $default = config('database.default');
    config(["database.connections.{$name}" => config("database.connections.{$default}")]);
    DB::purge($name);
    $pdo = DB::connection($name)->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    return $pdo;
}

/** @param  list<mixed>  $params */
function accountsRaceValue(PDO $pdo, string $sql, array $params = []): mixed
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}

/** @param  list<mixed>  $params */
function accountsRaceRun(PDO $pdo, string $sql, array $params = []): void
{
    $pdo->prepare($sql)->execute($params);
}

/**
 * Runs $make in a committed transaction on connection A, with the factories writing there.
 *
 * @template T
 *
 * @param  Closure(): T  $make
 * @return T
 */
function accountsRaceCommitted(Closure $make): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('accounts_race_a');
    try {
        return DB::connection('accounts_race_a')->transaction($make);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function accountsRaceCleanup(PDO $pdo, string $marker): void
{
    $pdo->exec("SET lock_timeout = '0'");
    $pdo->exec('SET session_replication_role = replica');
    $list = $pdo->prepare("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition");
    $list->execute();
    // A doctor has a random id, so the marker finds them by their login.
    $pdo->prepare('DELETE FROM doctor_specialities WHERE doctor_id IN (SELECT id FROM doctors WHERE user_id >= ?::uuid)')->execute([$marker]);
    $pdo->prepare('DELETE FROM doctors WHERE user_id >= ?::uuid')->execute([$marker]);
    foreach ($list->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM ledger_balances WHERE account_id >= ?::uuid')->execute([$marker]);
    $pdo->exec('SET session_replication_role = DEFAULT');
}

/**
 * B takes its snapshot, then A runs $first and commits, then B runs $second. Each work is a list of [sql, params].
 * Returns the error text of each side, or null for the side that committed.
 *
 * @param  list<array{0: string, 1?: list<mixed>}>  $first
 * @param  list<array{0: string, 1?: list<mixed>}>  $second
 * @return array{0: ?string, 1: ?string}
 */
function accountsRaceSecondLoses(PDO $a, PDO $b, string $isolation, array $first, array $second): array
{
    foreach ([$a, $b] as $pdo) {
        $pdo->exec("SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL {$isolation}");
    }
    $run = function (PDO $pdo, array $work): ?string {
        try {
            if (! $pdo->inTransaction()) {
                $pdo->beginTransaction();
            }
            foreach ($work as $step) {
                $pdo->prepare($step[0])->execute($step[1] ?? []);
            }
            $pdo->commit();

            return null;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return $e->getMessage();
        }
    };

    $b->beginTransaction();
    accountsRaceValue($b, 'SELECT 1');
    $errors = [$run($a, $first), $run($b, $second)];

    foreach ([$a, $b] as $pdo) {
        $pdo->exec('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    return $errors;
}

/**
 * A committed family: a holder (the group's holder row), $adults more adults and $dependants dependants.
 *
 * @return array{group: string, holder: string, holderPerson: string, holderUser: string}
 */
function accountsRaceFamily(int $max, int $adults = 0, int $dependants = 0): array
{
    return accountsRaceCommitted(function () use ($max, $adults, $dependants): array {
        $group = FamilyGroup::factory()->create(['max_members_snapshot' => $max]);
        $holder = FamilyMember::factory()->holder()->create(['family_group_id' => $group->id]);
        FamilyMember::factory()->count($adults)->adult()->create(['family_group_id' => $group->id]);
        FamilyMember::factory()->count($dependants)->dependant()->create(['family_group_id' => $group->id]);
        $person = Person::query()->findOrFail($holder->person_id);

        return ['group' => $group->id, 'holder' => $holder->id, 'holderPerson' => $person->id, 'holderUser' => (string) $person->user_id];
    });
}

/** @return list<string> committed person ids: logins when $withLogin, dependants (no login) otherwise */
function accountsRacePersons(int $count, bool $withLogin): array
{
    return accountsRaceCommitted(fn (): array => array_values(array_map(
        fn (Person $person): string => $person->id,
        ($withLogin ? Person::factory() : Person::factory()->dependant())->count($count)->create()->all(),
    )));
}

/** @return array{0: string, 1: list<mixed>} an INSERT of one pending invitation (family_adult unless $kind says) */
function accountsRaceInvite(string $group, ?string $person, string $invitedBy, string $kind = 'family_adult'): array
{
    $code = $kind === 'own_account' ? null : bin2hex(random_bytes(32));
    $scopes = $kind === 'caregiver' ? '{bookings}' : null;

    return ["INSERT INTO account_invitations (kind, phone_hash, phone_last3, family_group_id, person_id, scopes, invite_code_hash,
            invited_by, expires_at)
        VALUES (?, decode(?, 'hex'), '123', ?, ?, ?::text[], decode(?, 'hex'), ?, now() + interval '7 days')",
        [$kind, bin2hex(random_bytes(32)), $kind === 'caregiver' ? null : $group, $kind === 'family_adult' ? null : $person, $scopes, $code, $invitedBy]];
}

/** @return array{0: string, 1: list<mixed>} */
function accountsRaceMember(string $group, string $person, string $role): array
{
    return ['INSERT INTO family_members (family_group_id, person_id, member_role, can_manage_dependants, joined_at) VALUES (?, ?, ?, ?, now())',
        [$group, $person, $role, $role === 'dependant' ? 'false' : 'true']];
}

function accountsRaceLost(?string $error, string ...$expected): bool
{
    if ($error === null) {
        return false;
    }
    foreach ([...$expected, 'could not serialize'] as $needle) {
        if (str_contains($error, $needle)) {
            return true;
        }
    }

    return false;
}

beforeEach(function (): void {
    $this->marker = (string) Str::uuid7();
    TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
    $this->a = accountsRacePdo('accounts_race_a');
    $this->b = accountsRacePdo('accounts_race_b');
});

afterEach(function (): void {
    foreach ([$this->a, $this->b] as $pdo) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
    accountsRaceCleanup($this->a, $this->marker);
});

describe('member limit (decision 12)', function (): void {
    it('two dependant adds at limit minus one: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(3, adults: 1);
        [$first, $second] = accountsRacePersons(2, withLogin: false);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [accountsRaceMember($family['group'], $first, 'dependant')], [accountsRaceMember($family['group'], $second, 'dependant')]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'family member limit'))->toBeTrue($bError ?? 'B committed')
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL', [$family['group']]))->toBe(3);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('two invitations at limit minus one: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(2);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [accountsRaceInvite($family['group'], null, $family['holderUser'])], [accountsRaceInvite($family['group'], null, $family['holderUser'])]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'family member limit'))->toBeTrue($bError ?? 'B committed')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM account_invitations WHERE family_group_id = ? AND status = 'pending'", [$family['group']]))->toBe(1);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('an invitation against an add-dependant at limit minus one: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(2);
        [$child] = accountsRacePersons(1, withLogin: false);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [accountsRaceMember($family['group'], $child, 'dependant')], [accountsRaceInvite($family['group'], null, $family['holderUser'])]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'family member limit'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('an accept at exactly members plus pending = limit commits', function (string $isolation): void {
        $family = accountsRaceFamily(2);
        [$invitee] = accountsRacePersons(1, withLogin: true);
        $invite = accountsRaceInvite($family['group'], null, $family['holderUser']);
        $invitation = (string) accountsRaceValue($this->a, $invite[0].' RETURNING id', $invite[1]);
        $login = (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [$invitee]);

        [$aError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [
            ["UPDATE account_invitations SET status = 'accepted', responded_at = now(), accepted_user_id = ? WHERE id = ? AND status = 'pending'", [$login, $invitation]],
            accountsRaceMember($family['group'], $invitee, 'adult'),
        ], []);

        expect($aError)->toBeNull()
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL', [$family['group']]))->toBe(2);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('the last adult leaving against a dependant added: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        [$child] = accountsRacePersons(1, withLogin: false);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [['UPDATE family_members SET left_at = now() WHERE id = ?', [$family['holder']]]], [accountsRaceMember($family['group'], $child, 'dependant')]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'last-adult rule'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);
});

describe('holders (decision 12)', function (): void {
    it('one live holder per group: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        accountsRaceRun($this->a, 'UPDATE family_members SET left_at = now() WHERE id = ?', [$family['holder']]);
        [$first, $second] = accountsRacePersons(2, withLogin: true);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [accountsRaceMember($family['group'], $first, 'holder')], [accountsRaceMember($family['group'], $second, 'holder')]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'family_members_one_holder'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('two new groups held by one person at the same moment: one commits', function (string $isolation): void {
        [$person] = accountsRacePersons(1, withLogin: true);
        $login = (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [$person]);
        $create = function () use ($person, $login): array {
            [$group, $member] = [(string) Str::uuid7(), (string) Str::uuid7()];

            return [
                ["INSERT INTO family_groups (id, name, holder_user_id, holder_member_id, max_members_snapshot) VALUES (?, 'Race family', ?, ?, 6)", [$group, $login, $member]],
                ["INSERT INTO family_members (id, family_group_id, person_id, member_role, can_manage_dependants, joined_at) VALUES (?, ?, ?, 'holder', true, now())", [$member, $group, $person]],
            ];
        };

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, $create(), $create());

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'family_members_one_held_group'))->toBeTrue($bError ?? 'B committed')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM family_members WHERE person_id = ? AND member_role = 'holder' AND left_at IS NULL", [$person]))->toBe(1);
    })->with(ACCOUNTS_RACE_LEVELS);
});

describe('invitations (decision 14)', function (): void {
    it('one open invitation per phone and target: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        $invite = accountsRaceInvite($family['group'], null, $family['holderUser']);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$invite], [$invite]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'account_invitations_open_unique', 'family member limit'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('one pending own-account move per dependant, whatever the phone: one commits', function (string $isolation): void {
        $family = accountsRaceFamily(6, dependants: 1);
        $child = (string) accountsRaceValue($this->a, "SELECT person_id FROM family_members WHERE family_group_id = ? AND member_role = 'dependant'", [$family['group']]);

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [accountsRaceInvite($family['group'], $child, $family['holderUser'], 'own_account')],
            [accountsRaceInvite($family['group'], $child, $family['holderUser'], 'own_account')]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'account_invitations_own_account_unique'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);
});

describe('grants, requests, consent texts and number moves', function (): void {
    it('one live scope per source: one commits', function (string $isolation): void {
        [$person, $grantee] = accountsRacePersons(2, withLogin: true);
        $user = (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [$grantee]);
        $grant = ["INSERT INTO access_grants (person_id, grantee_type, grantee_id, scope, valid_from, granted_by, source)
            VALUES (?, 'user', ?, 'bookings', now(), ?, 'family_share')", [$person, $user, $user]];

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$grant], [$grant]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'access_grants_live_scope_unique'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('one open export and one open deletion per person: one commits', function (string $type, string $isolation): void {
        [$person] = accountsRacePersons(1, withLogin: true);
        $user = (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [$person]);
        $request = ["INSERT INTO data_rights_requests (person_id, requested_by, type, status, due_at) VALUES (?, ?, ?, 'received', now() + interval '30 days')",
            [$person, $user, $type]];

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$request], [$request]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'data_rights_requests_open_unique'))->toBeTrue($bError ?? 'B committed');
    })->with(['export', 'deletion'])->with(ACCOUNTS_RACE_LEVELS);

    it('one published version per key and language: one commits', function (string $isolation): void {
        $key = 'race_'.Str::lower(Str::random(8));
        $publish = fn (int $version): array => ["INSERT INTO consent_documents (key, audience, purposes, version, locale, title, body, is_required, status, published_at)
            VALUES (?, 'patient', '{sharing}', ?, 'bn', 'Race text', 'Race body', false, 'published', now())", [$key, $version]];

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$publish(1)], [$publish(2)]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'consent_documents_published_key_unique'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('one published key under a sign-up tick and language: one commits', function (string $isolation): void {
        $taken = (int) accountsRaceValue($this->a, "SELECT count(*) FROM consent_documents WHERE status = 'published' AND signup_tick = 2 AND locale = 'en'");
        expect($taken)->toBe(0);
        $publish = fn (): array => ["INSERT INTO consent_documents (key, audience, purposes, version, locale, title, body, signup_tick, is_required, status, published_at)
            VALUES (?, 'patient', '{offers}', 1, 'en', 'Race text', 'Race body', 2, false, 'published', now())", ['race_'.Str::lower(Str::random(8))]];

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$publish()], [$publish()]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, 'consent_documents_published_tick_unique'))->toBeTrue($bError ?? 'B committed');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('one open support move per user and per new number: one commits', function (string $same, string $isolation): void {
        [$first, $second] = accountsRacePersons(2, withLogin: true);
        $users = array_map(fn (string $person): string => (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [$person]), [$first, $second]);
        $newPhone = bin2hex(random_bytes(32));
        $move = fn (string $user, string $phone): array => ["INSERT INTO phone_change_requests (user_id, old_phone_hash, new_phone_hash, method, status, name_matched, birth_date_matched, wait_hours)
            VALUES (?, decode(?, 'hex'), decode(?, 'hex'), 'support_check', 'pending', true, true, 24)", [$user, bin2hex(random_bytes(32)), $phone]];
        [$aWork, $bWork] = $same === 'user'
            ? [$move($users[0], bin2hex(random_bytes(32))), $move($users[0], bin2hex(random_bytes(32)))]
            : [$move($users[0], $newPhone), $move($users[1], $newPhone)];

        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation, [$aWork], [$bWork]);

        expect($aError)->toBeNull()
            ->and(accountsRaceLost($bError, $same === 'user' ? 'phone_change_requests_support_user_unique' : 'phone_change_requests_support_new_phone_unique'))
            ->toBeTrue($bError ?? 'B committed');
    })->with(['user', 'new number'])->with(ACCOUNTS_RACE_LEVELS);
});

describe('legal holds against an erasure (decision 34)', function (): void {
    it('a hold waits for the erasure that holds the person row, and at REPEATABLE READ a stale one is refused', function (string $subject, string $isolation): void {
        [$person, $consult] = $subject === 'person'
            ? [accountsRacePersons(1, withLogin: true)[0], null]
            : accountsRaceCommitted(function (): array {
                $consult = Consult::factory()->create();

                return [$consult->person_id, $consult->id];
            });
        $staff = (string) accountsRaceValue($this->a, 'SELECT user_id FROM persons WHERE id = ?', [accountsRacePersons(1, withLogin: true)[0]]);
        $hold = ["INSERT INTO legal_holds (person_id, consult_id, reason, placed_by) VALUES (?, ?, 'Court order 2026 number 12345', ?)",
            [$consult === null ? $person : null, $consult, $staff]];
        $erase = ["UPDATE persons SET erased_at = now(), display_name = 'Erased person', birth_date = NULL WHERE id = ?", [$person]];

        // While the erasure holds the person row, the hold cannot get past it.
        $this->a->beginTransaction();
        accountsRaceRun($this->a, 'UPDATE persons SET updated_at = updated_at WHERE id = ?', [$person]);
        $this->b->exec("SET lock_timeout = '300ms'");
        $this->b->beginTransaction();
        $waited = null;
        try {
            $this->b->prepare($hold[0])->execute($hold[1]);
        } catch (PDOException $e) {
            $waited = $e->getMessage();
        }
        $this->b->rollBack();
        $this->a->rollBack();
        $this->b->exec("SET lock_timeout = '0'");
        expect($waited)->toContain('lock timeout');

        // B's snapshot is older than the committed erasure.
        [$aError, $bError] = accountsRaceSecondLoses($this->a, $this->b, $isolation,
            [['UPDATE persons SET updated_at = updated_at WHERE id = ?', [$person]], $erase], [$hold]);

        expect($aError)->toBeNull();
        if ($isolation === 'REPEATABLE READ') {
            expect($bError)->toContain('could not serialize');
        } else {
            // At READ COMMITTED the hold lands on the erased row; PlaceLegalHold re-reads under the lock and refuses.
            expect($bError)->toBeNull()
                ->and(accountsRaceValue($this->a, 'SELECT erased_at IS NOT NULL FROM persons WHERE id = ?', [$person]))->toBeTrue();
        }
    })->with(['person', 'consult'])->with(ACCOUNTS_RACE_LEVELS);
});

/*
 * The behaviour half of group A (step 2): the real Actions in forked children, each on its own connection, released
 * together (or one after the other's write, RaceTurn), at both isolation levels, with real commits. A child answers 'ok',
 * the code of an AccountsProblem, 'not_found', or 'error: ...'. The pattern of FlowsRaceTest and RevokeRaceTest.
 */

const ACCOUNTS_RACE_CHILD = 'accounts_race_child';

/**
 * @param  list<Closure(): mixed>  $works
 * @return list<string> what each child answered, in the order of $works
 */
function accountsRaceParallel(string $isolation, array $works): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.ACCOUNTS_RACE_CHILD => $config]);

    $children = [];
    foreach ($works as $work) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('accountsRaceParallel: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            accountsRaceChild($pair[1], $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }
    $ready = array_map(fn (mixed $socket): string => (string) fread($socket, 5), array_values($children));
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }
    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }

    return $ready === array_fill(0, count($works), 'ready') ? $results : ['error: a child did not get ready', ...$results];
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function accountsRaceChild(mixed $socket, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(ACCOUNTS_RACE_CHILD);
        DB::connection(ACCOUNTS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        app()->forgetScopedInstances();
        app()->instance(StepUpGate::class, new class implements StepUpGate
        {
            public function isFresh(): bool
            {
                return true;
            }
        });
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work();
            $result = 'ok';
        } catch (AccountsProblem $problem) {
            $result = $problem->problem;
        } catch (NotFoundHttpException) {
            $result = 'not_found';
        }
    } catch (Throwable $e) {
        $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** A committed login of the patient side with their own person. @return array{0: User, 1: Person} */
function accountsRaceLogin(): array
{
    return accountsRaceCommitted(function (): array {
        $phone = '+88017'.random_int(10000000, 99999999);
        $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);

        return [$user, Person::factory()->create(['user_id' => $user->id])];
    });
}

/** A committed pending invitation with a code the test knows ('123456'), to $to. @param array<string, mixed> $change */
function accountsRaceInvitation(User $to, array $change): AccountInvitation
{
    return accountsRaceCommitted(function () use ($to, $change): AccountInvitation {
        $id = (string) Str::uuid7();

        return AccountInvitation::factory()->create([
            'id' => $id, 'phone_hash' => $to->phone_hash, 'phone_last3' => substr((string) $to->phone_enc, -3), 'invite_code_hash' => InviteCodeMac::of($id, '123456'), ...$change,
        ]);
    });
}

function accountsRaceAccept(User $by, AccountInvitation $invitation, string $code = '123456'): Closure
{
    return accountsRaceMayAct(fn () => app(AcceptInvitation::class)->handle($by, $invitation->id, $code, ['family_membership' => true], ['family_membership' => 1]));
}

function accountsRaceDependant(User $actor, ?string $group): Closure
{
    return fn () => app(AddDependant::class)->handle($actor, $group, ['display_name' => 'Tuni', 'birth_date' => '2020-05-01', 'sex' => 'female', 'preferred_language' => 'bn'], Relationship::Daughter,
        ['signup_required' => true, 'signup_optional' => false], ['signup_required' => 1, 'signup_optional' => 1], false);
}

function accountsRaceAdultInvite(User $actor, ?string $group): Closure
{
    return accountsRaceMayAct(fn () => app(InviteFamilyAdult::class)->handle($actor, $group, '+88018'.random_int(10000000, 99999999), Relationship::Spouse));
}

/**
 * $work with the permissions to act for a dependant and to invite an adult for everyone: there is no permission catalogue
 * in these races, and what they decide has its own tests (SecurityRoundRolesTest, HandOverInvitationsTest).
 */
function accountsRaceMayAct(Closure $work): Closure
{
    return function () use ($work): void {
        app()->instance(PermissionLookup::class, new class implements PermissionLookup
        {
            public function permissionsFor(User $user): array
            {
                return [AccountPermissions::ACTING_FOR, AccountPermissions::FAMILY];
            }
        });
        $work();
    };
}

/** @return list<string> the live side roles of an account */
function accountsRaceRoles(PDO $pdo, string $user): array
{
    $statement = $pdo->prepare("SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND ur.revoked_at IS NULL AND r.code IN ('FAD', 'CG') ORDER BY r.code");
    $statement->execute([$user]);

    return $statement->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Two works that really overlap, in a fixed order, with no pause to rely on. $first runs in a transaction that stays
 * open and signals (RaceTurn); $second starts at the signal; $first commits only when PostgreSQL itself shows a session
 * waiting for one of its locks. $then, if given, runs in $first's transaction at that moment, just before the commit.
 * A $second that ends without ever waiting has not met $first: $first then answers with an error, so a case can never
 * pass with one side after the other. Every wait ends at a signal or at what PostgreSQL reports; the limits only end a
 * broken run, so they are a minute long, for a machine under full load.
 *
 * @param  Closure(): mixed  $first
 * @param  Closure(): mixed  $second
 * @param  (Closure(): mixed)|null  $then
 * @return list<string> what $first (with $then) and $second answered
 */
function accountsRaceOverlap(string $isolation, Closure $first, Closure $second, ?Closure $then = null): array
{
    [$turn, $over] = [RaceTurn::path(), RaceTurn::path()];
    try {
        return accountsRaceParallel($isolation, [
            fn () => DB::transaction(function () use ($first, $then, $turn, $over): void {
                $first();
                RaceTurn::signal($turn);
                accountsRaceUntilWaitedFor($over);
                if ($then !== null) {
                    $then();
                }
            }),
            function () use ($second, $turn, $over): void {
                try {
                    RaceTurn::await($turn, 60_000);
                    $second();
                } finally {
                    RaceTurn::signal($over);
                }
            },
        ]);
    } finally {
        array_map(RaceTurn::cleanUp(...), [$turn, $over]);
    }
}

/** Returns once another session waits for a lock this session holds (pg_locks is read live, also at REPEATABLE READ). $over signalled before that is an error. */
function accountsRaceUntilWaitedFor(string $over, int $timeoutMs = 60_000): void
{
    $deadline = hrtime(true) + $timeoutMs * 1_000_000;
    while (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid)))')) {
        clearstatcache(true, $over);
        if (is_file($over)) {
            throw new RuntimeException('accountsRaceOverlap: the second side ended without waiting for the first, the two never met');
        }
        if (hrtime(true) > $deadline) {
            throw new RuntimeException("accountsRaceOverlap: after {$timeoutMs} ms the second side neither waits for the first nor has ended");
        }
        usleep(10_000);
    }
}

describe('group A, the real Actions', function (): void {
    beforeEach(function (): void {
        accountsRaceCommitted(function (): void {
            (new SettingDefinitionSeeder)->run();
            (new ConsentDocumentSeeder)->run();
            (new NotificationTemplateSeeder)->run();
        });
        // Its key is no uuid, so the marker cleanup does not find it; after the test's own transaction has rolled back.
        $pdo = $this->a;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    });

    it('two first things that each make the family: one group, the loser leaves nothing behind', function (string $first, string $second, string $isolation): void {
        [$user, $person] = accountsRaceLogin();
        $work = ['dependant' => accountsRaceDependant($user, null), 'invitation' => accountsRaceAdultInvite($user, null)];

        $results = accountsRaceParallel($isolation, [$work[$first], $work[$second]]);

        $count = fn (string $sql): int => (int) accountsRaceValue($this->a, $sql, [$this->marker]);
        sort($results);
        expect($results)->toBe(['already_holds_family', 'ok'])
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM family_members WHERE person_id = ? AND member_role = 'holder'", [$person->id]))->toBe(1)
            ->and($count('SELECT count(*) FROM family_groups WHERE id >= ?'))->toBe(1)
            ->and($count("SELECT count(*) FROM family_members WHERE member_role = 'dependant' AND id >= ?") + $count('SELECT count(*) FROM account_invitations WHERE id >= ?'))->toBe(1);
    })->with([['dependant', 'dependant'], ['invitation', 'invitation'], ['dependant', 'invitation']])->with(ACCOUNTS_RACE_LEVELS);

    it('the last place in a family goes to one of a dependant and an invitation', function (string $isolation): void {
        $family = accountsRaceFamily(2);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);

        $results = accountsRaceParallel($isolation, [accountsRaceDependant($holder, $family['group']), accountsRaceAdultInvite($holder, $family['group'])]);

        sort($results);
        expect($results)->toBe(['family_full', 'ok']);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('an invitation is accepted once', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        [$invitee, $person] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $family['holderUser']]);

        $results = accountsRaceParallel($isolation, [accountsRaceAccept($invitee, $invitation), accountsRaceAccept($invitee, $invitation)]);

        expect(array_count_values($results)['ok'] ?? 0)->toBe(1, json_encode($results))
            ->and(array_values(array_diff($results, ['ok'])))->toBeIn([['already_member'], ['invitation_ended']])
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id = ?', [$person->id]))->toBe(1)
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM consent_records WHERE person_id = ? AND context = 'family'", [$person->id]))->toBe(1)
            ->and(accountsRaceRoles($this->a, $invitee->id))->toBe(['FAD']);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('an accept against a cancel: one of the two, never a member of a cancelled invitation', function (string $order, string $isolation): void {
        $family = accountsRaceFamily(6);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        [$invitee, $person] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $holder->id]);
        $accept = accountsRaceAccept($invitee, $invitation);
        $cancel = fn () => app(CancelInvitation::class)->family($holder, $family['group'], $invitation->id);

        // Every order is held open until the other side waits for it (accountsRaceOverlap), so the two always meet.
        // accept first: the cancel waits for the invitation row the accept has taken.
        // cancel first: the accept waits for that row at its code check.
        // cancel after the code check: the family row is held, the accept passes its code check and waits for the family,
        // and only then the cancel runs and commits; the accept goes on to its take with the invitation gone.
        [$accepted, $cancelled] = match ($order) {
            'accept first' => accountsRaceOverlap($isolation, $accept, $cancel),
            'cancel first' => array_reverse(accountsRaceOverlap($isolation, $cancel, $accept)),
            'cancel after the code check' => array_reverse(accountsRaceOverlap($isolation,
                fn () => FamilyGroup::query()->whereKey($family['group'])->lockForUpdate()->firstOrFail(), $accept, $cancel)),
        };

        $wins = $order === 'accept first';
        expect([$accepted, $cancelled])->toBe($wins ? ['ok', 'invitation_ended'] : ['invitation_ended', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe($wins ? 'accepted' : 'cancelled')
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id = ?', [$person->id]))->toBe($wins ? 1 : 0);
    })->with(['accept first', 'cancel first', 'cancel after the code check'])->with(ACCOUNTS_RACE_LEVELS);

    it('wrong codes at the same moment are each counted: no free try', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        [$invitee] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $family['holderUser']]);

        $results = accountsRaceParallel($isolation, [accountsRaceAccept($invitee, $invitation, '000000'), accountsRaceAccept($invitee, $invitation, '000001')]);

        expect($results)->toBe(['invite_code_wrong', 'invite_code_wrong'])
            ->and((int) accountsRaceValue($this->a, 'SELECT code_attempts FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe(2);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('the holder role handed to an adult who is being removed: one of the two, always one holder', function (string $isolation): void {
        $family = accountsRaceFamily(6, adults: 1);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $member = (string) accountsRaceValue($this->a, "SELECT id FROM family_members WHERE family_group_id = ? AND member_role = 'adult'", [$family['group']]);

        $results = accountsRaceParallel($isolation, [
            fn () => app(TransferHolder::class)->handle($holder, $family['group'], $member),
            fn () => app(RemoveFamilyAdult::class)->handle($holder, $family['group'], $member),
        ]);

        sort($results);
        expect($results)->toBe(['not_found', 'ok'])
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM family_groups g JOIN family_members m ON m.id = g.holder_member_id
                WHERE g.id = ? AND m.member_role = 'holder' AND m.left_at IS NULL", [$family['group']]))->toBe(1);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('the last adult leaves while a dependant is added: never a dependant alone', function (string $firstMove, string $isolation): void {
        $family = accountsRaceFamily(6);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $leave = fn () => app(LeaveFamily::class)->handle($holder, $family['group']);
        $add = accountsRaceDependant($holder, $family['group']);

        // Whoever goes first holds the family row until the other one waits for it; the second then looks again under the lock.
        $results = $firstMove === 'leave' ? accountsRaceOverlap($isolation, $leave, $add) : accountsRaceOverlap($isolation, $add, $leave);

        $live = fn (string $roles): int => (int) accountsRaceValue($this->a, "SELECT count(*) FROM family_members WHERE family_group_id = ? AND left_at IS NULL AND member_role {$roles}", [$family['group']]);
        expect($results)->toBe(['ok', $firstMove === 'leave' ? 'not_found' : 'last_adult_with_dependants'])
            ->and(['adults' => $live("<> 'dependant'"), 'dependants' => $live("= 'dependant'")])->toBe($firstMove === 'leave' ? ['adults' => 0, 'dependants' => 0] : ['adults' => 1, 'dependants' => 1]);
    })->with(['leave', 'add'])->with(ACCOUNTS_RACE_LEVELS);

    it('the last caregiver link ended against a new one accepted: the role follows the links, in both orders', function (string $firstMove, string $isolation): void {
        [$patient, $person] = accountsRaceLogin();
        [$other, $otherPerson] = accountsRaceLogin();
        [$caregiver] = accountsRaceLogin();
        $first = accountsRaceInvitation($caregiver, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'], 'invited_by' => $patient->id]);
        $second = accountsRaceInvitation($caregiver, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $otherPerson->id, 'scopes' => ['bookings'], 'invited_by' => $other->id]);
        expect(accountsRaceParallel('READ COMMITTED', [accountsRaceAccept($caregiver, $first)]))->toBe(['ok'])
            ->and(accountsRaceRoles($this->a, $caregiver->id))->toBe(['CG']);
        $link = (string) accountsRaceValue($this->a, 'SELECT id FROM caregiver_links WHERE person_id = ?', [$person->id]);
        $moves = ['end' => fn () => app(EndCaregiverLink::class)->handle($patient, $link), 'accept' => accountsRaceAccept($caregiver, $second)];
        $turn = RaceTurn::path();

        $results = accountsRaceParallel($isolation, [
            fn () => DB::transaction(function () use ($moves, $firstMove, $turn): void {
                $moves[$firstMove]();
                RaceTurn::signal($turn);
                usleep(300_000);
            }),
            function () use ($moves, $firstMove, $turn): void {
                RaceTurn::await($turn);
                $moves[$firstMove === 'end' ? 'accept' : 'end']();
            },
        ]);
        RaceTurn::cleanUp($turn);

        expect($results)->toBe(['ok', 'ok'])
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM caregiver_links WHERE caregiver_user_id = ? AND status = 'active'", [$caregiver->id]))->toBe(1)
            ->and(accountsRaceRoles($this->a, $caregiver->id))->toBe(['CG']);
    })->with(['end', 'accept'])->with(ACCOUNTS_RACE_LEVELS);

    it('one NID saved for two people at once: one saves, the other is refused without a reason', function (string $isolation): void {
        [$first, $firstPerson] = accountsRaceLogin();
        [$second, $secondPerson] = accountsRaceLogin();
        $nid = (string) random_int(1_000_000_000, 9_999_999_999);

        $results = accountsRaceParallel($isolation, [
            fn () => app(SaveIdentity::class)->handle($first, $firstPerson->id, ['nid' => $nid]),
            fn () => app(SaveIdentity::class)->handle($second, $secondPerson->id, ['nid' => $nid]),
        ]);

        sort($results);
        expect($results)->toBe(['nid_unavailable', 'ok']);
    })->with(ACCOUNTS_RACE_LEVELS);
});

/*
 * Security review RW8A-SEC: the retries and the moment between "may I" and the write. Same children, same fixtures.
 */
describe('group A after the security review', function (): void {
    beforeEach(function (): void {
        accountsRaceCommitted(function (): void {
            (new SettingDefinitionSeeder)->run();
            (new ConsentDocumentSeeder)->run();
            (new NotificationTemplateSeeder)->run();
        });
        $pdo = $this->a;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    });

    it('adds the dependant on the second attempt after a serialization failure', function (string $isolation): void {
        $family = accountsRaceFamily(6);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $add = accountsRaceDependant($holder, $family['group']);

        $results = accountsRaceParallel($isolation, [function () use ($add): void {
            $failed = false;
            ConsentRecord::creating(function () use (&$failed): void {
                if (! $failed) {
                    $failed = true;
                    DB::statement("DO $$ BEGIN RAISE EXCEPTION 'could not serialize access' USING ERRCODE = 'serialization_failure'; END $$");
                }
            });
            $add();
            throw_unless($failed, RuntimeException::class, 'the first attempt did not fail');
        }]);

        expect($results)->toBe(['ok'])
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM family_members WHERE family_group_id = ? AND member_role = 'dependant'", [$family['group']]))->toBe(1)
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM persons WHERE display_name = 'Tuni' AND id >= ?", [$this->marker]))->toBe(1);
    })->with(ACCOUNTS_RACE_LEVELS);

    it('two first saves of one person never blame the NID', function (string $isolation): void {
        [$user, $person] = accountsRaceLogin();
        $save = fn (string $address): Closure => fn () => app(SaveIdentity::class)->handle($user, $person->id, ['address' => $address]);

        // The second insert waits at the unique key of the person until the first commits.
        $results = accountsRaceOverlap($isolation, $save('House 1'), $save('House 2'));

        expect($results)->toBe(['ok', 'ok'])
            ->and(PersonIdentity::on('accounts_race_a')->where('person_id', $person->id)->sole()->address_enc)->toBe('House 2');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('a manager being removed cannot widen a link, invite a caregiver or let one in', function (string $what, bool $removed, string $isolation): void {
        $family = accountsRaceFamily(6, adults: 1, dependants: 1);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $member = FamilyMember::on('accounts_race_a')->where('family_group_id', $family['group'])->where('member_role', 'adult')->sole();
        $child = (string) FamilyMember::on('accounts_race_a')->where('family_group_id', $family['group'])->where('member_role', 'dependant')->value('person_id');
        $manager = User::on('accounts_race_a')->findOrFail(Person::on('accounts_race_a')->findOrFail($member->person_id)->user_id);
        [$caregiver] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($caregiver, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $child, 'scopes' => ['bookings'], 'invited_by' => $manager->id]);
        if ($what === 'widen') {
            expect(accountsRaceParallel('READ COMMITTED', [accountsRaceAccept($caregiver, $invitation)]))->toBe(['ok']);
        }
        $link = (string) accountsRaceValue($this->a, 'SELECT id FROM caregiver_links WHERE person_id = ?', [$child]);
        $work = [
            'widen' => fn () => app(ChangeCaregiverScopes::class)->handle($manager, $link, ['bookings', 'payments'], true, null),
            'invite' => fn () => app(InviteCaregiver::class)->handle($manager, $child, '+8801899'.random_int(100000, 999999), ['bookings'], null, ['caregiver_link' => 1]),
            'accept' => accountsRaceAccept($caregiver, $invitation),
        ][$what];

        // The first side holds the family row until the manager's write waits for it: the write has passed its first check, and
        // the accept its code check, by then and must ask again under the lock. Only then the removal runs, if there is one.
        $results = accountsRaceOverlap($isolation,
            fn () => FamilyGroup::query()->whereKey($family['group'])->lockForUpdate()->firstOrFail(), accountsRaceMayAct($work),
            $removed ? fn () => app(RemoveFamilyAdult::class)->handle($holder, $family['group'], $member->id) : null);

        expect($results)->toBe(['ok', $removed ? ($what === 'accept' ? 'invitation_ended' : 'not_found') : 'ok'])
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM access_grants WHERE person_id = ? AND scope = 'payments' AND revoked_at IS NULL", [$child]))->toBe($what === 'widen' && ! $removed ? 1 : 0)
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM account_invitations WHERE person_id = ? AND status = 'pending'", [$child]))->toBe($what === 'invite' && ! $removed ? 2 : 0);
    })->with(['widen', 'invite', 'accept'])->with(['the manager is removed' => [true], 'the manager stays' => [false]])->with(ACCOUNTS_RACE_LEVELS);
});

/** $work in one transaction with a single attempt: a deadlock or a serialization failure is an error, not a second try. */
function accountsRaceOnce(Closure $work): Closure
{
    return fn () => DB::transaction($work);
}

/*
 * Review RW8AF: the lock of an account against its own invitations, the caps of the health lists, two families of the same
 * adults. Same children, same fixtures.
 */
describe('group A after the review of the fix round', function (): void {
    beforeEach(function (): void {
        accountsRaceCommitted(function (): void {
            (new SettingDefinitionSeeder)->run();
            (new ConsentDocumentSeeder)->run();
            (new NotificationTemplateSeeder)->run();
        });
        $pdo = $this->a;
        $this->beforeApplicationDestroyed(fn () => $pdo->exec('DELETE FROM setting_definitions'));
    });

    it('an accept against the lock of the sender: let in before it, or an ended invitation, also when the account is open again', function (string $kind, string $order, string $isolation): void {
        [$sender, $person] = accountsRaceLogin();
        $family = $kind === 'family_adult' ? accountsRaceFamily(6) : null;
        if ($family !== null) {
            [$sender, $person] = [User::on('accounts_race_a')->findOrFail($family['holderUser']), Person::on('accounts_race_a')->findOrFail($family['holderPerson'])];
        }
        [$invitee, $invited] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['invited_by' => $sender->id] + ($family !== null
            ? ['family_group_id' => $family['group']]
            : ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings']]));
        $accept = accountsRaceAccept($invitee, $invitation);
        $lock = fn () => app(LockAccount::class)->byOwnerLink($sender->id);
        // What the accept waits for once its code was right: the family, or the person cared for.
        $hold = fn () => $family !== null
            ? FamilyGroup::query()->whereKey($family['group'])->lockForUpdate()->firstOrFail()
            : Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail();

        // accept first: the lock waits for the sender's row, which the accept holds.
        // lock first: the accept waits for the invitation row, which the lock has ended.
        // locked and open again: both happen after the code check, so only the ended invitation is left to refuse the accept.
        [$accepted, $locked] = match ($order) {
            'accept first' => accountsRaceOverlap($isolation, $accept, $lock),
            'lock first' => array_reverse(accountsRaceOverlap($isolation, $lock, $accept)),
            'locked and open again' => array_reverse(accountsRaceOverlap($isolation, $hold, $accept, function () use ($lock, $sender): void {
                $lock();
                User::query()->whereKey($sender->id)->update(['status' => 'active']);
            })),
        };

        $in = $order === 'accept first';
        expect([$accepted, $locked])->toBe([$in ? 'ok' : 'invitation_ended', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe($in ? 'accepted' : 'cancelled')
            ->and(accountsRaceValue($this->a, 'SELECT status FROM users WHERE id = ?', [$sender->id]))->toBe($order === 'locked and open again' ? 'active' : 'locked')
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id = ?', [$invited->id])
                + (int) accountsRaceValue($this->a, 'SELECT count(*) FROM caregiver_links WHERE caregiver_user_id = ?', [$invitee->id]))->toBe($in ? 1 : 0);
    })->with(['family_adult', 'caregiver'])->with(['accept first', 'lock first', 'locked and open again'])->with(ACCOUNTS_RACE_LEVELS);

    it('a holder who dissolves the family while the account is locked: no deadlock over the invitations still waiting', function (): void {
        $family = accountsRaceFamily(6);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        [$invitee] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $holder->id]);

        // The lock has the user row, the leave waits for it; the lock then goes on to the invitations. One attempt each.
        $results = accountsRaceOverlap('READ COMMITTED',
            fn () => app(SecondStepLock::class)->lockUser($holder->id),
            accountsRaceOnce(fn () => app(LeaveFamily::class)->handle($holder, $family['group'])),
            fn () => app(LockAccount::class)->byOwnerLink($holder->id));

        expect($results)->toBe(['ok', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe('cancelled')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE action = 'invitation.cancelled' AND subject_id = ?", [$invitation->id]))->toBe(1);
    });

    it('a hand-over while the account of the old holder is locked: no deadlock over the invitations still waiting', function (): void {
        $family = accountsRaceFamily(6, adults: 1);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $next = (string) accountsRaceValue($this->a, "SELECT id FROM family_members WHERE family_group_id = ? AND member_role = 'adult'", [$family['group']]);
        [$invitee] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $holder->id]);

        $results = accountsRaceOverlap('READ COMMITTED',
            fn () => app(SecondStepLock::class)->lockUser($holder->id),
            accountsRaceOnce(fn () => app(TransferHolder::class)->handle($holder, $family['group'], $next)),
            fn () => app(LockAccount::class)->byOwnerLink($holder->id));

        expect($results)->toBe(['ok', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe('cancelled')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE action = 'invitation.cancelled' AND subject_id = ?", [$invitation->id]))->toBe(1);
    });

    it('a decline just before the lock of the sender stays a decline', function (string $isolation): void {
        [$sender, $person] = accountsRaceLogin();
        [$invitee] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'], 'invited_by' => $sender->id]);

        $results = accountsRaceOverlap($isolation,
            fn () => app(DeclineInvitation::class)->handle($invitee, $invitation->id),
            fn () => app(LockAccount::class)->byOwnerLink($sender->id));

        expect($results)->toBe(['ok', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe('declined')
            ->and(accountsRaceValue($this->a, 'SELECT status FROM users WHERE id = ?', [$sender->id]))->toBe('locked');
    })->with(ACCOUNTS_RACE_LEVELS);

    it('an accept against the hand-over of the family: a member let in before it stays, after it the invitation is over', function (string $order, string $isolation): void {
        $family = accountsRaceFamily(6, adults: 1);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $next = (string) accountsRaceValue($this->a, "SELECT id FROM family_members WHERE family_group_id = ? AND member_role = 'adult'", [$family['group']]);
        [$invitee, $person] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['family_group_id' => $family['group'], 'invited_by' => $holder->id]);
        $accept = accountsRaceAccept($invitee, $invitation);
        $handOver = fn () => app(TransferHolder::class)->handle($holder, $family['group'], $next);

        // accept first: the hand-over waits for the family. Hand-over first: the accept waits for the invitation, or for the
        // family when its code was checked before the hand-over began.
        [$accepted, $handed] = match ($order) {
            'accept first' => accountsRaceOverlap($isolation, $accept, $handOver),
            'hand-over first' => array_reverse(accountsRaceOverlap($isolation, $handOver, $accept)),
            'hand-over after the code check' => array_reverse(accountsRaceOverlap($isolation,
                fn () => FamilyGroup::query()->whereKey($family['group'])->lockForUpdate()->firstOrFail(), $accept, $handOver)),
        };

        $in = $order === 'accept first';
        expect([$accepted, $handed])->toBe([$in ? 'ok' : 'invitation_ended', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe($in ? 'accepted' : 'cancelled')
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id = ? AND left_at IS NULL', [$person->id]))->toBe($in ? 1 : 0)
            ->and(accountsRaceValue($this->a, 'SELECT holder_member_id FROM family_groups WHERE id = ?', [$family['group']]))->toBe($next);
    })->with(['accept first', 'hand-over first', 'hand-over after the code check'])->with(ACCOUNTS_RACE_LEVELS);

    it('an accept against the PIN reset of the sender: let in before it stays, after it the invitation is over', function (string $order, string $isolation): void {
        [$sender, $person] = accountsRaceLogin();
        [$invitee] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($invitee, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'], 'invited_by' => $sender->id]);
        $accept = accountsRaceAccept($invitee, $invitation);
        $reset = fn () => app(ResetPin::class)->handle(User::query()->findOrFail($sender->id), FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN);

        // accept first: the reset waits for the sender's row, which the accept holds. Reset first: the accept waits for the
        // invitation. Reset after the code check: the accept waits for the person, and then finds the invitation gone.
        [$accepted, $done] = match ($order) {
            'accept first' => accountsRaceOverlap($isolation, $accept, $reset),
            'reset first' => array_reverse(accountsRaceOverlap($isolation, $reset, $accept)),
            'reset after the code check' => array_reverse(accountsRaceOverlap($isolation,
                fn () => Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail(), $accept, $reset)),
        };

        $in = $order === 'accept first';
        expect([$accepted, $done])->toBe([$in ? 'ok' : 'invitation_ended', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe($in ? 'accepted' : 'cancelled')
            ->and(accountsRaceValue($this->a, 'SELECT pin_reset_at IS NOT NULL FROM users WHERE id = ?', [$sender->id]))->toBeTrue()
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM caregiver_links WHERE caregiver_user_id = ?', [$invitee->id]))->toBe($in ? 1 : 0);
    })->with(['accept first', 'reset first', 'reset after the code check'])->with(ACCOUNTS_RACE_LEVELS);

    it('a send against "sign out my other devices" of the same account: sent before it is ended, after it nothing is written', function (string $order, string $isolation): void {
        $family = accountsRaceFamily(6);
        $sender = User::query()->findOrFail($family['holderUser']);
        $device = accountsRaceCommitted(fn (): DeviceSession => DeviceSession::factory()->create(['user_id' => $sender->id]));
        $invite = accountsRaceAdultInvite($sender, $family['group']);
        $send = function () use ($invite, $device): void {
            app(AuditContext::class)->setDeviceSessionId((string) $device->getKey());
            $invite();
        };
        $signOut = fn () => app(SignOutOtherDevices::class)->handle(User::query()->findOrFail($sender->id), null);

        [$sent, $out] = $order === 'send first'
            ? accountsRaceOverlap($isolation, $send, $signOut)
            : array_reverse(accountsRaceOverlap($isolation, $signOut, $send));

        expect($out)->toBe('ok')
            ->and($sent)->{$order === 'send first' ? 'toBe' : 'toContain'}($order === 'send first' ? 'ok' : 'AuthenticationException')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM account_invitations WHERE invited_by = ? AND status = 'pending'", [$sender->id]))->toBe(0)
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM account_invitations WHERE invited_by = ? AND status = 'cancelled'", [$sender->id]))->toBe($order === 'send first' ? 1 : 0);
    })->with(['send first', 'sign-out first'])->with(ACCOUNTS_RACE_LEVELS);

    it('an adult leaves or is removed while their account is locked: no deadlock over the invitations still waiting', function (string $way): void {
        $family = accountsRaceFamily(6, adults: 1, dependants: 1);
        $holder = User::on('accounts_race_a')->findOrFail($family['holderUser']);
        $member = FamilyMember::on('accounts_race_a')->where('family_group_id', $family['group'])->where('member_role', 'adult')->sole();
        $child = (string) FamilyMember::on('accounts_race_a')->where('family_group_id', $family['group'])->where('member_role', 'dependant')->value('person_id');
        $adult = User::on('accounts_race_a')->findOrFail(Person::on('accounts_race_a')->findOrFail($member->person_id)->user_id);
        [$carer] = accountsRaceLogin();
        $invitation = accountsRaceInvitation($carer, ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $child, 'scopes' => ['bookings'], 'invited_by' => $adult->id]);

        // The lock has the user row, the other side waits for it; the lock then goes on to the invitations. One attempt each.
        $results = accountsRaceOverlap('READ COMMITTED',
            fn () => app(SecondStepLock::class)->lockUser($adult->id),
            accountsRaceOnce(fn () => $way === 'leaves'
                ? app(LeaveFamily::class)->handle($adult, $family['group'])
                : app(RemoveFamilyAdult::class)->handle($holder, $family['group'], $member->id)),
            fn () => app(LockAccount::class)->byOwnerLink($adult->id));

        expect($results)->toBe(['ok', 'ok'])
            ->and(accountsRaceValue($this->a, 'SELECT status FROM account_invitations WHERE id = ?', [$invitation->id]))->toBe('cancelled')
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM audit_logs WHERE action = 'invitation.cancelled' AND subject_id = ?", [$invitation->id]))->toBe(1);
    })->with(['leaves', 'is removed']);

    it('two adds at 199 rows: one gets the last place', function (string $what, string $isolation): void {
        [$user, $person] = accountsRaceLogin();
        $model = $what === 'allergy' ? PersonAllergy::class : PersonCondition::class;
        accountsRaceCommitted(fn () => $model::factory()->count(199)->create(['person_id' => $person->id, 'recorded_by' => $user->id]));
        $add = $what === 'allergy'
            ? fn () => app(AddAllergy::class)->handle($user, $person->id, ['substance' => 'Penicillin', 'substance_generic' => null, 'reaction_enc' => null, 'severity' => 'mild'])
            : fn () => app(AddCondition::class)->handle($user, $person->id, ['text_enc' => 'Asthma', 'onset_on' => null, 'status' => 'active']);

        $results = accountsRaceOverlap($isolation, $add, $add);

        expect($results)->toBe(['ok', 'health_list_full'])
            ->and($model::on('accounts_race_a')->where('person_id', $person->id)->count())->toBe(200);
    })->with(['allergy', 'condition'])->with(ACCOUNTS_RACE_LEVELS);

    it('two accepts in two families of the same adults: no deadlock, no second attempt', function (): void {
        $logins = [accountsRaceLogin(), accountsRaceLogin()];
        usort($logins, fn (array $a, array $b): int => $a[0]->id <=> $b[0]->id);
        [[$low, $lowPerson], [$high, $highPerson]] = $logins;
        $family = fn (Person $holder, Person $adult): string => accountsRaceCommitted(function () use ($holder, $adult): string {
            $group = FamilyGroup::factory()->create(['max_members_snapshot' => 6]);
            FamilyMember::factory()->holder()->create(['family_group_id' => $group->id, 'person_id' => $holder->id]);
            FamilyMember::factory()->adult()->create(['family_group_id' => $group->id, 'person_id' => $adult->id]);

            return $group->id;
        });
        [$ofLow, $ofHigh] = [$family($lowPerson, $highPerson), $family($highPerson, $lowPerson)];
        [[$one, $onePerson], [$two, $twoPerson]] = [accountsRaceLogin(), accountsRaceLogin()];
        $byHigh = accountsRaceInvitation($one, ['family_group_id' => $ofHigh, 'invited_by' => $high->id]);
        $byLow = accountsRaceInvitation($two, ['family_group_id' => $ofLow, 'invited_by' => $low->id]);

        // The first side has the lowest user row; the other accept waits for it and must hold no other user row by then,
        // because the first side now needs them all.
        $results = accountsRaceOverlap('READ COMMITTED',
            fn () => app(SecondStepLock::class)->lockUser($low->id),
            accountsRaceOnce(accountsRaceAccept($one, $byHigh)),
            accountsRaceAccept($two, $byLow));

        expect($results)->toBe(['ok', 'ok'])
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id IN (?, ?)', [$onePerson->id, $twoPerson->id]))->toBe(2)
            ->and(array_map(fn (User $user): array => accountsRaceRoles($this->a, $user->id), [$low, $high, $one, $two]))->toBe([['FAD'], ['FAD'], ['FAD'], ['FAD']]);
    });

    it('one person joins a family while somebody is let in to care for them: no deadlock, no second attempt', function (string $order): void {
        $family = accountsRaceFamily(6);
        [$nasrin, $person] = accountsRaceLogin();
        [$carer] = accountsRaceLogin();
        $join = accountsRaceOnce(accountsRaceAccept($nasrin, accountsRaceInvitation($nasrin, ['family_group_id' => $family['group'], 'invited_by' => $family['holderUser']])));
        $care = accountsRaceOnce(accountsRaceAccept($carer, accountsRaceInvitation($carer,
            ['kind' => 'caregiver', 'family_group_id' => null, 'person_id' => $person->id, 'scopes' => ['bookings'], 'invited_by' => $nasrin->id])));

        if ($order === 'care first') {
            // The care has the person row; the join waits for it and must hold no user row by then, because the care needs them.
            $results = accountsRaceOverlap('READ COMMITTED', fn () => Person::query()->whereKey($person->id)->lockForUpdate()->firstOrFail(), $join, $care);
        } else {
            // The join stops with its user rows locked, just before the member row, until the care waits for it.
            [$turn, $over] = [RaceTurn::path(), RaceTurn::path()];
            try {
                $results = accountsRaceParallel('READ COMMITTED', [
                    function () use ($join, $turn, $over): void {
                        FamilyMember::creating(function () use ($turn, $over): void {
                            RaceTurn::signal($turn);
                            accountsRaceUntilWaitedFor($over);
                        });
                        $join();
                    },
                    function () use ($care, $turn, $over): void {
                        try {
                            RaceTurn::await($turn, 60_000);
                            $care();
                        } finally {
                            RaceTurn::signal($over);
                        }
                    },
                ]);
            } finally {
                array_map(RaceTurn::cleanUp(...), [$turn, $over]);
            }
        }

        expect($results)->toBe(['ok', 'ok'])
            ->and((int) accountsRaceValue($this->a, 'SELECT count(*) FROM family_members WHERE person_id = ? AND left_at IS NULL', [$person->id]))->toBe(1)
            ->and((int) accountsRaceValue($this->a, "SELECT count(*) FROM caregiver_links WHERE person_id = ? AND status = 'active'", [$person->id]))->toBe(1);
    })->with(['care first', 'join first']);
});
