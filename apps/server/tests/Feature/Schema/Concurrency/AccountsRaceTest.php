<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\FamilyGroup;
use App\Modules\Accounts\Models\FamilyMember;
use App\Modules\Accounts\Models\Person;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    foreach ($list->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
    }
    $pdo->prepare('DELETE FROM ledger_balances WHERE account_id >= ?::uuid')->execute([$marker]);
    $pdo->prepare('DELETE FROM doctor_specialities WHERE doctor_id >= ?::uuid')->execute([$marker]);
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
        $move = fn (string $user, string $phone): array => ["INSERT INTO phone_change_requests (user_id, old_phone_hash, new_phone_hash, method, status, name_matched, birth_date_matched)
            VALUES (?, decode(?, 'hex'), decode(?, 'hex'), 'support_check', 'pending', true, true)", [$user, bin2hex(random_bytes(32)), $phone]];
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
