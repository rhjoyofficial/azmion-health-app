<?php

declare(strict_types=1);

use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\ResetPin;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Actions\SetPin;
use App\Modules\Foundation\Actions\VerifyPin;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\PinHasher;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FactorsFixtures;

/*
 * WP-07 verifier round 5, R5-L1: an Action whose transaction PostgreSQL may end and the framework then runs again
 * (DB::transaction($work, 2), SecondStepLock::run) must read inside that transaction everything it writes. A User model
 * loaded BEFORE the transaction and saved inside it goes wrong on the second run: the first run's save was rolled back,
 * but the model believes its values are stored (Eloquent synced its originals after the save), so the second run
 * writes only the columns whose value differs, or nothing at all. The Action then reports success while the old state
 * stays: after an admin reset the old PIN still verifies; after a forgot-PIN reset the account still demands a reset.
 *
 * The second run is forced, not left to chance, with a real serialization failure at one exact point: the statement
 * right after the Action's save of the user row (after the save has returned). The Action runs on its own connection
 * at REPEATABLE READ that really commits (A). When A has saved the user row, a second connection (B) changes one device
 * row of the account and commits, and A then locks that row: PostgreSQL ends A's transaction with 40001 ("could not
 * serialize access due to concurrent update"). The framework rolls back and runs the Action again with a fresh view
 * (R17). What must hold after the reported success is what the Action says it did.
 *
 * ChangePin and SetPin have the same shape. In the running app every column they set differs on a second run (a new
 * salt in the hash, a later time), so they were safe in effect; here the clock stands still between the two runs, as
 * it can within one tick, and the time of the change is then lost the same way.
 *
 * Fixtures are committed through connection B and removed at the end by their UUIDv7 key (audit rows by time).
 */

const FRESH_RETRY_A = 'fresh_retry_a';
const FRESH_RETRY_B = 'fresh_retry_b';

/** $work with $connection as the default one: the Actions and models use the DB facade. */
function freshRetryOn(string $connection, Closure $work): mixed
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection($connection);
    try {
        return $work();
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** $make in one transaction on B that commits. */
function freshRetryCommitted(Closure $make): mixed
{
    return freshRetryOn(FRESH_RETRY_B, fn (): mixed => DB::connection(FRESH_RETRY_B)->transaction($make));
}

/**
 * Runs $action on A and forces ONE second run of its transaction at the statement after its first save of the user row
 * (see the file comment).
 *
 * @return array{forced: bool, runsAfter: int} forced: the failure happened; runsAfter: lockUser statements after it
 *                                             (the Action started again)
 */
function freshRetryForced(string $deviceId, Closure $action): array
{
    $seen = ['armed' => false, 'forced' => false, 'runsAfter' => 0];
    DB::connection(FRESH_RETRY_A)->listen(function (QueryExecuted $query) use ($deviceId, &$seen): void {
        if ($query->connectionName !== FRESH_RETRY_A) {
            return;
        }
        if ($seen['forced']) {
            if (str_starts_with($query->sql, 'UPDATE users SET updated_at = updated_at')) {
                $seen['runsAfter']++;
            }

            return;
        }
        if ($seen['armed']) {
            $seen['forced'] = true;
            DB::connection(FRESH_RETRY_B)->update("UPDATE device_sessions SET last_seen_at = last_seen_at + interval '1 second' WHERE id = ?", [$deviceId]);
            DB::connection(FRESH_RETRY_A)->select('SELECT id FROM device_sessions WHERE id = ? FOR UPDATE', [$deviceId]);

            return;
        }
        if (preg_match('/^update "users" set "pin_hash"/i', $query->sql) === 1) {
            $seen['armed'] = true;
        }
    });
    freshRetryOn(FRESH_RETRY_A, $action);

    return ['forced' => $seen['forced'], 'runsAfter' => $seen['runsAfter']];
}

/** The account as it is now, read on B. */
function freshRetryUser(string $id): User
{
    return User::on(FRESH_RETRY_B)->findOrFail($id);
}

/** A committed device row of the account (the row the forced failure is raised on). */
function freshRetryDevice(string $userId): string
{
    return (string) DeviceSession::factory()->create(['user_id' => $userId])->getKey();
}

beforeEach(function (): void {
    $this->clock = TestClock::install(CarbonImmutable::now('UTC')->startOfSecond()->format('Y-m-d H:i:s'));
    $settings = config('database.connections.'.config('database.default'));
    config(['database.connections.'.FRESH_RETRY_A => [...$settings, 'isolation_level' => 'repeatable read']]);
    config(['database.connections.'.FRESH_RETRY_B => $settings]);
    DB::purge(FRESH_RETRY_A);
    DB::purge(FRESH_RETRY_B);
    $this->marker = (string) Str::uuid7();
    $b = DB::connection(FRESH_RETRY_B);
    $this->since = (string) $b->scalar('SELECT clock_timestamp()');
    // The Actions read the settings on A: the catalogue is committed for the test when none is, and removed after
    // RefreshDatabase's rollback has let go of the rows.
    if ((int) $b->scalar('SELECT count(*) FROM setting_definitions') === 0) {
        freshRetryCommitted(fn () => (new SettingDefinitionSeeder)->run());
        $this->beforeApplicationDestroyed(function (): void {
            DB::connection(FRESH_RETRY_B)->statement('DELETE FROM setting_definitions');
            DB::purge(FRESH_RETRY_B);
        });
    }
});

afterEach(function (): void {
    foreach ([FRESH_RETRY_A, FRESH_RETRY_B] as $name) {
        while (DB::connection($name)->transactionLevel() > 0) {
            DB::connection($name)->rollBack();
        }
    }
    $pdo = DB::connection(FRESH_RETRY_B)->getPdo();
    $pdo->exec('SET session_replication_role = replica');
    $tables = $pdo->query("SELECT c.relname FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
        WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
    }
    $pdo->prepare('DELETE FROM audit_logs WHERE created_at >= ?::timestamptz')->execute([$this->since]);
    $pdo->exec('SET session_replication_role = DEFAULT');
    DB::purge(FRESH_RETRY_A);
    DB::purge(FRESH_RETRY_B);
});

it('SignIn: an admin reset of a second step that PostgreSQL runs twice still clears the old PIN (R5-L1)', function (): void {
    [$admin, $staff, $device] = freshRetryCommitted(function (): array {
        $admin = FactorsFixtures::user(['ADM']);
        $staff = FactorsFixtures::user(['OPS']);
        // Locked out and forced to reset: the case an admin reset is for.
        $staff->forceFill(['pin_reset_required' => true, 'pin_locked_until' => CarbonImmutable::now()->addMinutes(20)])->save();

        return [$admin->id, $staff->id, freshRetryDevice($staff->id)];
    });

    $run = freshRetryForced($device, fn () => app(ResetSecondStep::class)->handle(
        User::query()->findOrFail($admin), User::query()->findOrFail($staff), 'Lost phone, checked by video call'));

    $after = freshRetryUser($staff);
    $seen = json_encode(['run' => $run, 'pin_hash set' => $after->pin_hash !== null, 'pin_reset_required' => $after->pin_reset_required,
        'pin_locked_until' => $after->pin_locked_until?->toIso8601ZuluString()]);
    expect($run)->toBe(['forced' => true, 'runsAfter' => 1], $seen)
        ->and($after->pin_hash)->toBeNull($seen)
        ->and(app(PinHasher::class)->check($staff, FactorsFixtures::PIN, $after->pin_hash))->toBeFalse($seen)
        ->and($after->pin_reset_required)->toBeFalse($seen)
        ->and($after->pin_locked_until)->toBeNull($seen)
        ->and(DB::connection(FRESH_RETRY_B)->table('device_sessions')->where('id', $device)->value('revoked_at'))->not->toBeNull($seen)
        ->and(DB::connection(FRESH_RETRY_B)->table('audit_logs')->where('subject_type', 'user_two_factor')
            ->where('action', 'two_factor.reset_by_admin')->where('created_at', '>=', $this->since)->count())->toBe(1, $seen);
});

it('SignIn: a forgot-PIN reset that PostgreSQL runs twice clears the lock and the forced reset, and starts the cool-off (R5-L1)', function (): void {
    [$patient, $device] = freshRetryCommitted(function (): array {
        $patient = FactorsFixtures::user(['PAT']);
        $patient->forceFill(['pin_reset_required' => true, 'pin_locked_until' => CarbonImmutable::now()->addMinutes(20)])->save();

        return [$patient->id, freshRetryDevice($patient->id)];
    });

    $run = freshRetryForced($device, fn () => app(ResetPin::class)->handle(User::query()->findOrFail($patient), FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN));

    $after = freshRetryUser($patient);
    $now = $this->clock->now()->toIso8601ZuluString();
    $seen = json_encode(['run' => $run, 'pin_reset_required' => $after->pin_reset_required, 'pin_locked_until' => $after->pin_locked_until?->toIso8601ZuluString(),
        'pin_reset_at' => $after->pin_reset_at?->toIso8601ZuluString(), 'pin_changed_at' => $after->pin_changed_at?->toIso8601ZuluString()]);
    expect($run)->toBe(['forced' => true, 'runsAfter' => 1], $seen)
        ->and(app(PinHasher::class)->check($patient, FactorsFixtures::PIN, $after->pin_hash))->toBeFalse($seen)
        ->and($after->pin_reset_required)->toBeFalse($seen)
        ->and($after->pin_locked_until)->toBeNull($seen)
        ->and($after->pin_reset_at?->toIso8601ZuluString())->toBe($now, $seen)
        ->and($after->pin_changed_at?->toIso8601ZuluString())->toBe($now, $seen);
    // The new PIN signs in: the account no longer demands a reset and is no longer locked.
    expect(FactorsFixtures::problem(fn () => freshRetryOn(FRESH_RETRY_B, fn () => app(VerifyPin::class)->handle(freshRetryUser($patient), FactorsFixtures::OTHER_PIN))))
        ->toBeNull($seen);
});

it('SignIn: a PIN change that PostgreSQL runs twice records the time of the change (R5-L1, same shape)', function (): void {
    [$patient, $device] = freshRetryCommitted(function (): array {
        $patient = FactorsFixtures::user(['PAT']);

        return [$patient->id, freshRetryDevice($patient->id)];
    });

    $run = freshRetryForced($device, fn () => app(ChangePin::class)->handle(User::query()->findOrFail($patient), FactorsFixtures::PIN,
        FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN));

    $after = freshRetryUser($patient);
    $seen = json_encode(['run' => $run, 'pin_changed_at' => $after->pin_changed_at?->toIso8601ZuluString()]);
    expect($run)->toBe(['forced' => true, 'runsAfter' => 1], $seen)
        ->and(app(PinHasher::class)->check($patient, FactorsFixtures::OTHER_PIN, $after->pin_hash))->toBeTrue($seen)
        ->and(app(PinHasher::class)->check($patient, FactorsFixtures::PIN, $after->pin_hash))->toBeFalse($seen)
        ->and($after->pin_changed_at?->toIso8601ZuluString())->toBe($this->clock->now()->toIso8601ZuluString(), $seen);
});

it('SignIn: a first PIN set in the admin-opened window that PostgreSQL runs twice records the time of the change (R5-L1, same shape)', function (): void {
    [$staff, $device] = freshRetryCommitted(function (): array {
        $admin = FactorsFixtures::user(['ADM']);
        // After an admin reset: no PIN, the PIN method on, the enrolment window open.
        $staff = FactorsFixtures::user(['OPS'], pin: null);
        UserTwoFactor::query()->where('user_id', $staff->id)
            ->update(['enrol_until' => CarbonImmutable::now()->addHours(24), 'enrol_opened_by' => $admin->id]);

        return [$staff->id, freshRetryDevice($staff->id)];
    });

    $run = freshRetryForced($device, fn () => app(SetPin::class)->handle(User::query()->findOrFail($staff), FactorsFixtures::OTHER_PIN, FactorsFixtures::OTHER_PIN));

    $after = freshRetryUser($staff);
    $seen = json_encode(['run' => $run, 'pin_changed_at' => $after->pin_changed_at?->toIso8601ZuluString()]);
    expect($run)->toBe(['forced' => true, 'runsAfter' => 1], $seen)
        ->and(app(PinHasher::class)->check($staff, FactorsFixtures::OTHER_PIN, $after->pin_hash))->toBeTrue($seen)
        ->and($after->pin_changed_at?->toIso8601ZuluString())->toBe($this->clock->now()->toIso8601ZuluString(), $seen)
        ->and(DB::connection(FRESH_RETRY_B)->table('user_two_factor')->where('user_id', $staff)->value('enrol_until'))->toBeNull($seen);
});
