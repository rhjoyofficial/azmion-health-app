<?php

declare(strict_types=1);

use App\Core\Database\Casts\Bytea;
use App\Models\User;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
 * WP-07 sign-in schema (plan-WP-07 step 1, migrations 2026_12_15_002000 to 002040): what the database itself
 * refuses. The two-step guard of decision 19 / R17 is a DEFERRABLE INITIALLY DEFERRED constraint trigger: a test
 * never commits (RefreshDatabase), so each guard case fires the deferred checks with SET CONSTRAINTS ALL IMMEDIATE.
 * Each refused value breaks exactly one CHECK (PostgreSQL names the first by name when two break).
 */

/** $write is refused when the deferred checks fire (as at COMMIT); the checks are deferred again afterwards. */
function signInRefusedAtCommit(Closure $write, string $message): void
{
    schemaRefuses(function () use ($write): void {
        $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }, $message);
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/** $write passes the deferred checks (as at COMMIT). */
function signInAcceptedAtCommit(Closure $write): void
{
    schemaAccepts(function () use ($write): void {
        $write();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    });
}

/**
 * A login of $kind holding the active roles $codes, with its second step on or off.
 *
 * @param  list<string>  $codes
 */
function signInUser(string $kind, array $codes, bool $enabled): User
{
    $user = User::factory()->kind($kind)->create();
    foreach ($codes as $code) {
        UserRole::factory()->code($code)->create(['user_id' => $user->id]);
    }
    UserTwoFactor::factory()->create([
        'user_id' => $user->id,
        'enabled' => $enabled,
        'disabled_at' => $enabled ? null : CarbonImmutable::now(),
        'disabled_reason' => $enabled ? null : 'user',
    ]);

    return $user;
}

function signInTurnTwoStepOff(User $user): void
{
    UserTwoFactor::query()->where('user_id', $user->id)
        ->update(['enabled' => false, 'disabled_at' => CarbonImmutable::now(), 'disabled_reason' => 'user']);
}

/**
 * One auth_tickets row: a valid second-step ticket unless $overrides say otherwise (hash values as raw bytes).
 *
 * @param  array<string, mixed>  $overrides
 */
function signInTicket(array $overrides = []): void
{
    $row = array_merge([
        'ticket_hash' => random_bytes(32),
        'kind' => 'second_step',
        'phone_hash' => random_bytes(32),
        'user_id' => array_key_exists('user_id', $overrides) ? $overrides['user_id'] : User::factory()->create()->id,
        'account_kind' => 'patient',
        'surface' => 'patient_web',
        'expires_at' => CarbonImmutable::now()->addMinutes(5)->format('Y-m-d H:i:s.uP'),
    ], $overrides);
    foreach (['ticket_hash', 'phone_hash'] as $column) {
        $row[$column] = is_string($row[$column]) ? Bytea::literal($row[$column]) : $row[$column];
    }

    DB::table('auth_tickets')->insert($row);
}

/**
 * One auth_events row: a valid pin_failed event of a fresh user unless $overrides say otherwise.
 *
 * @param  array<string, mixed>  $overrides
 */
function signInEvent(array $overrides = []): string
{
    $row = array_merge([
        'user_id' => array_key_exists('user_id', $overrides) ? $overrides['user_id'] : User::factory()->create()->id,
        'event' => 'pin_failed',
        'factor' => 'pin',
        'phone_hash' => null,
        'ip' => '203.0.113.0/24',
    ], $overrides);
    if (is_string($row['phone_hash'])) {
        $row['phone_hash'] = Bytea::literal($row['phone_hash']);
    }

    return (string) DB::table('auth_events')->insertGetId($row);
}

describe('the starter sign-in is gone (decision 3)', function (): void {
    it('has no name, password, remember token, email check or starter two-factor column on users', function (): void {
        $columns = DB::table('information_schema.columns')
            ->where('table_schema', 'public')->where('table_name', 'users')->pluck('column_name')->all();

        expect(array_intersect($columns, ['name', 'password', 'remember_token', 'email_verified_at', 'two_factor_secret',
            'two_factor_recovery_codes', 'two_factor_confirmed_at']))->toBe([]);
    });

    it('has no password reset or passkey table', function (): void {
        expect(DB::scalar("SELECT count(*) FROM pg_class WHERE relname IN ('password_reset_tokens', 'passkeys') AND relkind = 'r'"))->toBe(0);
    });
});

describe('users, user_two_factor and device_sessions columns (decisions 12, 13, 21, 22, 25, R4, R7)', function (): void {
    it('starts a new login without a PIN lock or a forced PIN reset', function (): void {
        $user = User::factory()->create();
        $row = DB::table('users')->where('id', $user->id)->first(['pin_locked_until', 'pin_reset_required', 'pin_changed_at', 'pin_reset_at']);

        expect($row?->pin_reset_required)->toBeFalse()
            ->and($row?->pin_locked_until)->toBeNull()
            ->and($row?->pin_changed_at)->toBeNull()
            ->and($row?->pin_reset_at)->toBeNull();
    });

    it('refuses a negative TOTP time step', function (): void {
        $row = UserTwoFactor::factory()->create();
        schemaRefuses(fn () => DB::table('user_two_factor')->where('id', $row->id)->update(['totp_last_step' => -1]), 'user_two_factor_totp_last_step_check');
        schemaAccepts(fn () => DB::table('user_two_factor')->where('id', $row->id)->update(['totp_last_step' => 59_000_000]));
    });

    it('keeps the enrolment window and the admin who opened it together (R7)', function (): void {
        $row = UserTwoFactor::factory()->create();
        $admin = User::factory()->kind('staff')->create();
        $until = CarbonImmutable::now()->addDay()->format('Y-m-d H:i:s.uP');

        schemaRefuses(fn () => DB::table('user_two_factor')->where('id', $row->id)->update(['enrol_until' => $until]), 'user_two_factor_enrol_window_check');
        schemaRefuses(fn () => DB::table('user_two_factor')->where('id', $row->id)->update(['enrol_opened_by' => $admin->id]), 'user_two_factor_enrol_window_check');
        schemaAccepts(fn () => DB::table('user_two_factor')->where('id', $row->id)->update(['enrol_until' => $until, 'enrol_opened_by' => $admin->id]));
    });

    it('stores a device trust token only as a 32-byte hash, unique (decision 21)', function (): void {
        $first = DeviceSession::factory()->create();
        $second = DeviceSession::factory()->create();
        $hash = random_bytes(32);

        schemaRefuses(fn () => DB::table('device_sessions')->where('id', $first->id)->update(['trust_token_hash' => Bytea::literal(random_bytes(16))]), 'device_sessions_trust_token_hash_check');
        DB::table('device_sessions')->where('id', $first->id)->update(['trust_token_hash' => Bytea::literal($hash)]);
        schemaRefuses(fn () => DB::table('device_sessions')->where('id', $second->id)->update(['trust_token_hash' => Bytea::literal($hash)]), 'device_sessions_trust_token_hash_unique');
    });

    it('records when a device last passed the second step, stepped up and ended (decisions 22, 25, R4)', function (): void {
        $session = DeviceSession::factory()->create();
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s.uP');

        schemaAccepts(fn () => DB::table('device_sessions')->where('id', $session->id)
            ->update(['second_step_at' => $now, 'step_up_at' => $now, 'ended_at' => $now]));
    });

    it('indexes completed phone moves by the old number for the reuse block (decision 38)', function (): void {
        $definition = DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'phone_change_requests_reuse_block_index'");

        expect($definition)->toContain('(old_phone_hash, completed_at)')
            ->and($definition)->toContain("WHERE (status = 'completed'::text)");
    });
});

describe('auth_tickets (decision 9, R12)', function (): void {
    it('accepts each kind and surface; a sign-up ticket has no user yet', function (string $kind, string $surface): void {
        schemaAccepts(fn () => signInTicket(['kind' => $kind, 'surface' => $surface, 'user_id' => $kind === 'sign_up' ? null : User::factory()->create()->id]));
    })->with([
        ['sign_up', 'patient_web'],
        ['second_step', 'console'],
        ['pin_reset', 'patient_app'],
        ['phone_change', 'admin'],
        ['freeze', 'doctor_app'],
    ]);

    it('refuses unknown kinds, surfaces and account kinds', function (string $column, string $value, string $constraint): void {
        schemaRefuses(fn () => signInTicket([$column => $value]), $constraint);
    })->with([
        ['kind', 'login', 'auth_tickets_kind_check'],
        ['surface', 'web', 'auth_tickets_surface_check'],
        ['account_kind', 'admin', 'auth_tickets_account_kind_check'],
    ]);

    it('keeps the ticket and the phone only as 32-byte hashes', function (): void {
        schemaRefuses(fn () => signInTicket(['ticket_hash' => random_bytes(16)]), 'auth_tickets_ticket_hash_check');
        schemaRefuses(fn () => signInTicket(['phone_hash' => random_bytes(31)]), 'auth_tickets_phone_hash_check');
    });

    it('ties the user to the kind: none for sign-up, always one otherwise', function (): void {
        schemaRefuses(fn () => signInTicket(['kind' => 'sign_up', 'user_id' => User::factory()->create()->id]), 'auth_tickets_user_check');
        schemaRefuses(fn () => signInTicket(['kind' => 'second_step', 'user_id' => null]), 'auth_tickets_user_check');
    });

    it('refuses a negative try count and a ticket hash used twice', function (): void {
        $hash = random_bytes(32);
        signInTicket(['ticket_hash' => $hash]);

        schemaRefuses(fn () => signInTicket(['attempts' => -1]), 'auth_tickets_attempts_check');
        schemaRefuses(fn () => signInTicket(['ticket_hash' => $hash]), 'auth_tickets_ticket_hash_unique');
    });
});

describe('auth_events (decision 12, R26)', function (): void {
    it('accepts every security event', function (string $event): void {
        schemaAccepts(fn () => signInEvent(['event' => $event, 'factor' => null]));
    })->with(['pin_failed', 'totp_failed', 'recovery_failed', 'pin_locked', 'pin_reset', 'two_step_off', 'two_step_on',
        'new_device', 'device_revoked', 'phone_changed', 'account_locked', 'code_voided', 'pin_ok', 'second_step_ok',
        'frozen_by_link', 'frozen_by_admin', 'number_returned']);

    it('refuses unknown events and factors', function (): void {
        schemaRefuses(fn () => signInEvent(['event' => 'login_failed']), 'auth_events_event_check');
        schemaRefuses(fn () => signInEvent(['factor' => 'sms']), 'auth_events_factor_check');
    });

    it('names a user or a phone hash (a code voided before any account exists)', function (): void {
        schemaAccepts(fn () => signInEvent(['user_id' => null, 'phone_hash' => random_bytes(32), 'event' => 'code_voided', 'factor' => 'code']));
        schemaRefuses(fn () => signInEvent(['user_id' => null, 'phone_hash' => random_bytes(31)]), 'auth_events_phone_hash_check');
        schemaRefuses(fn () => signInEvent(['user_id' => null, 'phone_hash' => null]), 'auth_events_subject_check');
    });

    it('keeps the address only as a network prefix (/24 for IPv4, /48 for IPv6)', function (string $ip, bool $accepted): void {
        $accepted
            ? schemaAccepts(fn () => signInEvent(['ip' => $ip]))
            : schemaRefuses(fn () => signInEvent(['ip' => $ip]), 'auth_events_ip_check');
    })->with([
        ['203.0.113.0/24', true],
        ['2001:db8:12::/48', true],
        ['203.0.113.7', false],
        ['203.0.113.7/24', false],
        ['203.0.0.0/16', false],
        ['2001:db8:12::1', false],
    ]);

    it('is append-only: an UPDATE is refused, the retention job may DELETE', function (): void {
        $id = signInEvent();

        schemaRefuses(fn () => DB::table('auth_events')->where('id', $id)->update(['event' => 'pin_ok']), 'append-only table auth_events: UPDATE refused');
        schemaAccepts(fn () => DB::table('auth_events')->where('id', $id)->delete());
        expect(DB::table('auth_events')->where('id', $id)->exists())->toBeFalse();
    });

    it('serves the lock count from (user_id, event, occurred_at DESC)', function (): void {
        $definition = DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'auth_events_user_event_index'");

        expect($definition)->toContain('(user_id, event, occurred_at DESC)');
    });
});

describe('the two-step guard (decision 19, R17, CR-05)', function (): void {
    it('refuses at commit a login with two-step off that holds a role outside PAT, FAD, DOC and DUT', function (string $kind, array $codes): void {
        signInRefusedAtCommit(fn () => signInUser($kind, $codes, false), 'two_step_required_by_role');
    })->with([
        'staff OPS' => ['staff', ['OPS']],
        'staff ADM and ML' => ['staff', ['ADM', 'ML']],
        'health worker' => ['staff', ['HW']],
        'patient who is also a caregiver' => ['patient', ['PAT', 'CG']],
        'doctor who is also a supervisor' => ['doctor', ['DOC', 'SUP']],
    ]);

    it('lets a login turn two-step off when every active role is on the CR-05 list', function (string $kind, array $codes): void {
        signInAcceptedAtCommit(fn () => signInUser($kind, $codes, false));
    })->with([
        'patient' => ['patient', ['PAT']],
        'patient and family adult' => ['patient', ['PAT', 'FAD']],
        'doctor' => ['doctor', ['DOC']],
        'doctor and duty doctor' => ['doctor', ['DOC', 'DUT']],
    ]);

    it('counts a login with no active role as one that may not turn two-step off', function (): void {
        signInRefusedAtCommit(fn () => signInUser('patient', [], false), 'two_step_required_by_role');
        signInAcceptedAtCommit(fn () => signInUser('patient', [], true));
    });

    it('refuses granting a role off the list while two-step is off', function (): void {
        $doctor = signInUser('doctor', ['DOC'], false);

        signInRefusedAtCommit(fn () => UserRole::factory()->code('SUP')->create(['user_id' => $doctor->id]), 'two_step_required_by_role');
        signInAcceptedAtCommit(fn () => UserRole::factory()->code('DUT')->create(['user_id' => $doctor->id]));
    });

    it('refuses revoking the last role of a login whose two-step is off', function (): void {
        $patient = signInUser('patient', ['PAT'], false);
        $grant = UserRole::query()->where('user_id', $patient->id)->sole();

        signInRefusedAtCommit(fn () => $grant->update(['revoked_at' => CarbonImmutable::now()]), 'two_step_required_by_role');
    });

    it('refuses turning two-step off while a role off the list is active, and allows it once that role is revoked', function (): void {
        $doctor = signInUser('doctor', ['DOC', 'SUP'], true);

        signInRefusedAtCommit(fn () => signInTurnTwoStepOff($doctor), 'two_step_required_by_role');

        UserRole::query()->where('user_id', $doctor->id)->whereRelation('role', 'code', 'SUP')->sole()
            ->update(['revoked_at' => CarbonImmutable::now()]);
        signInAcceptedAtCommit(fn () => signInTurnTwoStepOff($doctor));
    });

    it('refuses moving a second-step row or a role row to another login', function (): void {
        $first = signInUser('patient', ['PAT'], true);
        $second = User::factory()->create();

        schemaRefuses(fn () => UserTwoFactor::query()->where('user_id', $first->id)->update(['user_id' => $second->id]), 'user_two_factor rows never move');
        schemaRefuses(fn () => UserRole::query()->where('user_id', $first->id)->update(['user_id' => $second->id]), 'user_roles rows never move');
    });

    it('takes the user row lock first: the lock triggers sort before every other BEFORE trigger (R17)', function (string $table): void {
        $first = DB::scalar(
            'SELECT tgname FROM pg_trigger WHERE tgrelid = ?::regclass AND NOT tgisinternal AND (tgtype & 2) = 2 ORDER BY tgname LIMIT 1',
            [$table],
        );

        // The no-op UPDATE names a column that is no key (B-R4M1): the lock is FOR NO KEY UPDATE, so foreign-key
        // checks against the user pass (UserRowLockTest holds both halves with two connections).
        expect($first)->toBe("a_user_lock_{$table}")
            ->and(DB::scalar("SELECT pg_get_functiondef('foundation_lock_user_row()'::regprocedure)"))
            ->toContain('UPDATE users SET updated_at = updated_at')
            ->not->toContain('SET id = id');
    })->with(['user_two_factor', 'user_roles']);

    it('checks at commit: both guard triggers are DEFERRABLE INITIALLY DEFERRED', function (string $table): void {
        $trigger = DB::selectOne(
            'SELECT tgdeferrable, tginitdeferred FROM pg_trigger WHERE tgrelid = ?::regclass AND tgname = ?',
            [$table, "{$table}_two_step_role_guard"],
        );

        expect($trigger?->tgdeferrable)->toBeTrue()
            ->and($trigger?->tginitdeferred)->toBeTrue();
    })->with(['user_two_factor', 'user_roles']);
});

describe('roles.code (R17)', function (): void {
    it('never changes the code or the system flag of a system role', function (): void {
        $ops = Role::query()->where('code', 'OPS')->sole();

        schemaRefuses(fn () => $ops->update(['code' => 'OPX']), 'system role codes never change');
        schemaRefuses(fn () => $ops->refresh()->update(['is_system' => false]), 'system role codes never change');
    });

    it('lets a custom role change its code', function (): void {
        $role = Role::factory()->create();

        schemaAccepts(fn () => $role->update(['code' => 'XRENAMED']));
    });
});
