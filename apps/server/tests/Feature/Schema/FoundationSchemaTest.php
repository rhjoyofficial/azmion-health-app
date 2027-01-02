<?php

declare(strict_types=1);

use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Foundation\Models\DeletionLog;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\OtpCode;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Foundation\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;

/*
 * M01 Foundation (spec/02 section 2, plan-WP-03 step 4): what the database itself refuses.
 */

describe('users', function (): void {
    it('lets one phone hold one account of each kind, never two of the same kind (RT-17)', function (): void {
        User::factory()->withPhone('+8801711000001')->create();
        schemaAccepts(fn () => User::factory()->kind('doctor')->withPhone('+8801711000001')->create());
        schemaRefuses(fn () => User::factory()->withPhone('+8801711000001')->create(), 'users_phone_hash_kind_unique');
    });

    it('treats email case-blind and unique per kind', function (): void {
        User::factory()->kind('staff')->create(['email' => 'Ops@Example.com']);
        schemaRefuses(fn () => User::factory()->kind('staff')->create(['email' => 'ops@example.COM']), 'users_email_kind_unique');
        schemaAccepts(fn () => User::factory()->kind('doctor')->create(['email' => 'ops@example.com']));
    });

    it('stores the phone encrypted and finds it only through the blind index', function (): void {
        $user = User::factory()->withPhone('+8801711000002')->create();
        $raw = DB::table('users')->where('id', $user->id)->first();

        expect($raw->phone_enc)->not->toContain('8801711000002')
            ->and(User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, '+8801711000002')))->value('id'))
            ->toBe($user->id)
            ->and($user->fresh()?->phone_enc)->toBe('+8801711000002')
            ->and($user->fresh()?->phone_hash)->toBe(BlindIndex::of(BlindIndex::PHONE, '+8801711000002'));
    });

    it('refuses unknown kinds, locales, digit styles and statuses', function (string $column, string $value, string $constraint): void {
        schemaRefuses(fn () => User::factory()->create([$column => $value]), $constraint);
    })->with([
        ['account_kind', 'admin', 'users_account_kind_check'],
        ['locale', 'fr', 'users_locale_check'],
        ['digits', 'roman', 'users_digits_check'],
        ['status', 'deleted', 'users_status_check'],
    ]);

    it('needs a phone or an email unless erased, and an erased login keeps no phone, email or PIN', function (): void {
        schemaRefuses(fn () => User::factory()->create(['email' => null]), 'users_contact_check');
        schemaRefuses(fn () => User::factory()->withPhone()->create(['status' => 'erased', 'email' => null, 'erased_at' => now()]), 'users_erased');
        schemaRefuses(fn () => User::factory()->create(['status' => 'erased', 'erased_at' => now()]), 'users_erased_contact_check');
        schemaAccepts(fn () => User::factory()->create(['status' => 'erased', 'email' => null, 'erased_at' => now()]));
    });

    it('keeps phone and its blind index together', function (): void {
        schemaRefuses(fn () => User::factory()->create(['phone_enc' => '+8801711000003']), 'users_phone_pair_check');
    });

    it('has the system user: a locked staff login without phone, PIN or roles', function (): void {
        $system = User::query()->findOrFail(SystemActor::ID);

        expect($system->account_kind)->toBe('staff')
            ->and($system->status)->toBe('locked')
            ->and($system->email)->toBe(SystemActor::EMAIL)
            ->and($system->phone_hash)->toBeNull()
            ->and($system->pin_hash)->toBeNull()
            ->and(UserRole::query()->where('user_id', SystemActor::ID)->exists())->toBeFalse();
    });
});

describe('roles', function (): void {
    it('has the 15 system roles of spec/03 with their codes and account kinds', function (): void {
        $roles = Role::query()->where('is_system', true)->orderBy('code')->pluck('account_kind', 'code')->all();

        expect($roles)->toBe([
            'ADM' => 'staff', 'APR' => 'staff', 'CE' => 'staff', 'CG' => 'patient', 'DEP' => null, 'DOC' => 'doctor',
            'DUT' => 'doctor', 'FAD' => 'patient', 'FIN' => 'staff', 'HW' => 'staff', 'ML' => 'staff', 'OPS' => 'staff',
            'PAT' => 'patient', 'PU' => 'partner', 'SUP' => 'doctor',
        ])->and(Role::query()->where('code', 'DEP')->value('has_login'))->toBeFalse();
    });

    it('refuses a role with login but no kind, or a kind without login', function (): void {
        schemaRefuses(fn () => Role::factory()->create(['account_kind' => null]), 'roles_login_kind_check');
        schemaRefuses(fn () => Role::factory()->create(['has_login' => false]), 'roles_login_kind_check');
    });

    it('refuses a permission outside modules M01 to M16', function (): void {
        schemaRefuses(fn () => DB::table('permissions')->insert([
            'key' => 'x.y', 'module' => 'M17', 'description' => 'x', 'touches_health_data' => false,
        ]), 'permissions_module_check');
    });
});

describe('user_roles', function (): void {
    it('refuses a role of another account kind (spec/02 users, trigger)', function (): void {
        $patient = User::factory()->create();
        schemaRefuses(fn () => UserRole::factory()->code('DOC')->create(['user_id' => $patient->id]), 'role DOC needs a doctor account');
        schemaRefuses(fn () => UserRole::factory()->code('OPS')->create(['user_id' => $patient->id]), 'role OPS needs a staff account');
        schemaAccepts(fn () => UserRole::factory()->code('PAT')->create(['user_id' => $patient->id]));
        schemaAccepts(fn () => UserRole::factory()->code('CG')->create(['user_id' => $patient->id]));
    });

    it('refuses the dependant role for anyone: a dependant has no login', function (): void {
        $patient = User::factory()->create();
        schemaRefuses(fn () => UserRole::factory()->code('DEP')->create(['user_id' => $patient->id]), 'role DEP has no login');
    });

    it('refuses moving a role onto another kind of login by UPDATE', function (): void {
        $patient = User::factory()->create();
        $doctor = User::factory()->kind('doctor')->create();
        $grant = UserRole::factory()->code('PAT')->create(['user_id' => $patient->id]);
        schemaRefuses(fn () => $grant->update(['user_id' => $doctor->id]), 'role PAT needs a patient account');
    });

    it('refuses changing the kind of a login that holds active roles', function (): void {
        $patient = User::factory()->create();
        UserRole::factory()->code('PAT')->create(['user_id' => $patient->id]);
        schemaRefuses(fn () => $patient->update(['account_kind' => 'staff']), 'holds active roles');
    });

    it('allows one active grant per role and scope, and a new grant after a revoke', function (): void {
        $staff = User::factory()->kind('staff')->create();
        $grant = UserRole::factory()->code('OPS')->create(['user_id' => $staff->id]);
        schemaRefuses(fn () => UserRole::factory()->code('OPS')->create(['user_id' => $staff->id]), 'user_roles_active_unique');

        $grant->update(['revoked_at' => now()]);
        schemaAccepts(fn () => UserRole::factory()->code('OPS')->create(['user_id' => $staff->id]));
    });

    it('needs scope type and scope id together, from the spec list', function (): void {
        $partner = User::factory()->kind('partner')->create();
        schemaRefuses(fn () => UserRole::factory()->code('PU')->create(['user_id' => $partner->id, 'scope_type' => 'partner']), 'user_roles_scope_pair_check');
        schemaRefuses(fn () => UserRole::factory()->code('PU')->create([
            'user_id' => $partner->id, 'scope_type' => 'clinic', 'scope_id' => '019b1000-0000-7000-8000-0000000000aa',
        ]), 'user_roles_scope_type_check');
    });
});

describe('user_two_factor and otp_codes', function (): void {
    it('needs a secret for an authenticator step, and a time and reason when turned off', function (): void {
        schemaRefuses(fn () => UserTwoFactor::factory()->create(['method' => 'totp']), 'user_two_factor_totp_secret_check');
        schemaRefuses(fn () => UserTwoFactor::factory()->create(['enabled' => false]), 'user_two_factor_disabled_check');
        schemaRefuses(fn () => UserTwoFactor::factory()->create(['method' => 'sms']), 'user_two_factor_method_check');
        schemaAccepts(fn () => UserTwoFactor::factory()->totp()->create());
    });

    it('keeps one second step per login', function (): void {
        $user = User::factory()->create();
        UserTwoFactor::factory()->create(['user_id' => $user->id]);
        schemaRefuses(fn () => UserTwoFactor::factory()->create(['user_id' => $user->id]), 'user_two_factor_user_id_unique');
    });

    it('refuses more than 10 attempts and purposes outside the RT-50 list', function (): void {
        schemaRefuses(fn () => OtpCode::factory()->create(['attempts' => 11]), 'otp_codes_attempts_check');
        schemaRefuses(fn () => OtpCode::factory()->create(['purpose' => 'login']), 'otp_codes_purpose_check');
        schemaAccepts(fn () => OtpCode::factory()->create(['attempts' => 10, 'purpose' => 'consent_proof']));
    });
});

describe('device_sessions', function (): void {
    it('keeps the web app on the web platform and the phone apps off it', function (): void {
        schemaRefuses(fn () => DeviceSession::factory()->create(['app' => 'web', 'platform' => 'android']), 'device_sessions_app_platform_check');
        schemaRefuses(fn () => DeviceSession::factory()->create(['app' => 'doctor_app', 'platform' => 'web']), 'device_sessions_app_platform_check');
        schemaAccepts(fn () => DeviceSession::factory()->create(['app' => 'web', 'platform' => 'web']));
    });

    it('removes the API tokens of a device when the device row goes', function (): void {
        $device = DeviceSession::factory()->create();
        $token = $device->user->createToken('phone');
        DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->update(['device_session_id' => $device->id]);

        $device->delete();

        expect(DB::table('personal_access_tokens')->where('id', $token->accessToken->getKey())->exists())->toBeFalse();
    });
});

describe('deletion_logs', function (): void {
    it('is append-only: UPDATE, DELETE and TRUNCATE are refused by the database', function (): void {
        $log = DeletionLog::factory()->create();

        schemaRefuses(fn () => DB::table('deletion_logs')->where('id', $log->id)->update(['rule_value' => '1']), 'append-only table deletion_logs');
        schemaRefuses(fn () => DB::table('deletion_logs')->where('id', $log->id)->delete(), 'append-only table deletion_logs');
        schemaRefuses(fn () => DB::statement('TRUNCATE deletion_logs'), 'append-only table deletion_logs');
    });

    it('refuses unknown methods and triggers', function (): void {
        schemaRefuses(fn () => DeletionLog::factory()->create(['method' => 'shredded']), 'deletion_logs_method_check');
        schemaRefuses(fn () => DeletionLog::factory()->create(['trigger' => 'user']), 'deletion_logs_trigger_check');
    });
});

describe('ops tables', function (): void {
    it('refuses values outside their spec lists', function (string $table, array $row, string $constraint): void {
        schemaRefuses(fn () => DB::table($table)->insert($row), $constraint);
    })->with([
        'backup kind' => ['backup_runs', ['kind' => 'tape', 'started_at' => now(), 'status' => 'ok', 'target' => 't'], 'backup_runs_kind_check'],
        'backup status' => ['backup_runs', ['kind' => 'db_full', 'started_at' => now(), 'status' => 'done', 'target' => 't'], 'backup_runs_status_check'],
        'a proof of something that restored nothing' => ['backup_runs', ['kind' => 'db_full', 'started_at' => now(), 'status' => 'ok', 'target' => 't', 'proof' => '{}'], 'backup_runs_proof_check'],
        'a first file that names one before it' => ['deletion_shipments', ['number' => 1, 'until' => now(), 'rows' => 0, 'sha256' => str_repeat('a', 64), 'previous_sha256' => str_repeat('b', 64)], 'deletion_shipments_number_check'],
        'a later file that names none' => ['deletion_shipments', ['number' => 2, 'until' => now(), 'rows' => 0, 'sha256' => str_repeat('a', 64)], 'deletion_shipments_number_check'],
        'a hash that is none' => ['deletion_shipments', ['number' => 1, 'until' => now(), 'rows' => 0, 'sha256' => 'abc'], 'deletion_shipments_sha256_check'],
        'service' => ['service_checks', ['service' => 'My SQL', 'checked_at' => now(), 'ok' => true], 'service_checks_service_check'],
        'an alarm of no service' => ['service_alarms', ['service' => 'My SQL', 'started_at' => now()], 'service_alarms_service_check'],
        'an alarm that ends before it begins' => ['service_alarms', ['service' => 'calls', 'started_at' => now(), 'ended_at' => now()->subMinute()], 'service_alarms_ended_check'],
        'fraud score' => ['fraud_signals', ['signal' => 'other', 'subject_type' => 'users', 'subject_id' => SystemActor::ID,
            'score' => 101, 'details' => '{}', 'status' => 'open'], 'fraud_signals_score_check'],
        'fraud status' => ['fraud_signals', ['signal' => 'other', 'subject_type' => 'users', 'subject_id' => SystemActor::ID,
            'score' => 10, 'details' => '{}', 'status' => 'closed', 'reviewed_at' => now(), 'decided_note' => 'I looked at it', 'quiet_until' => now()], 'fraud_signals_status_check'],
        'fraud, decided without a word' => ['fraud_signals', ['signal' => 'other', 'subject_type' => 'users', 'subject_id' => SystemActor::ID,
            'score' => 10, 'details' => '{}', 'status' => 'confirmed', 'reviewed_at' => now(), 'quiet_until' => now()], 'fraud_signals_decided_check'],
        'fraud, a note of two letters' => ['fraud_signals', ['signal' => 'other', 'subject_type' => 'users', 'subject_id' => SystemActor::ID,
            'score' => 10, 'details' => '{}', 'status' => 'dismissed', 'reviewed_at' => now(), 'decided_note' => 'ok', 'quiet_until' => now()], 'fraud_signals_note_check'],
        'fraud, nothing counted' => ['fraud_signals', ['signal' => 'other', 'subject_type' => 'users', 'subject_id' => SystemActor::ID,
            'score' => 10, 'details' => '{}', 'status' => 'open', 'amount' => 0], 'fraud_signals_amount_check'],
    ]);

    it('has one open line of misuse for a subject, and puts the many old ones together (WP-25d)', function (): void {
        $step = require database_path('migrations/2026_12_31_025030_one_open_line_of_misuse.php');
        $step->down();
        $line = fn (string $status, string $at): string => DB::selectOne("INSERT INTO fraud_signals (signal, subject_type, subject_id, score, details, status, created_at, updated_at) VALUES ('other','users',?,10,'{}',?,?,?) RETURNING id",
            [SystemActor::ID, $status, $at, $at])->id;
        $line('open', '2026-12-01 06:00+00');
        $line('open', '2026-12-02 06:00+00');
        $newest = $line('open', '2026-12-03 06:00+00');
        $done = $line('confirmed', '2026-11-01 06:00+00');
        $step->up();

        $rows = DB::table('fraud_signals')->orderBy('created_at')->get()->keyBy('id');
        expect($rows)->toHaveCount(2)->and($rows[$newest]->times)->toBe(3)->and($rows[$newest]->quiet_until)->toBeNull()
            ->and($rows[$done]->times)->toBe(1)->and($rows[$done]->decided_note)->not->toBeNull()->and($rows[$done]->reviewed_at)->not->toBeNull();
        schemaRefuses(fn () => $line('open', '2026-12-04 06:00+00'), 'fraud_signals_one_open_unique');
    });
});

it('lets one copy of a kind run at a time', function (): void {
    $run = ['kind' => 'db_full', 'started_at' => now(), 'status' => 'running', 'target' => 't'];
    DB::table('backup_runs')->insert([$run, ['kind' => 'files_copy'] + $run, ['status' => 'ok'] + $run]);

    schemaRefuses(fn () => DB::table('backup_runs')->insert($run), 'backup_runs_one_running_unique');
});

// plan-WP-25 decisions 7 to 9: one row for each run of a rule that deletes after its time.
describe('retention_runs', function (): void {
    beforeEach(function (): void {
        $this->run = fn (array $row = []): array => $row + ['rule' => 'test.rule', 'setting' => 'retention.test.days', 'rule_value' => '30', 'status' => 'counted',
            'started_at' => now(), 'seen_at' => now(), 'finished_at' => now(), 'due' => 2, 'total' => 9];
        $this->released = ['released_by' => SystemActor::ID, 'released_at' => now(), 'release_reason' => 'Looked at the list'];
    });

    it('refuses what a run can never be', function (array $row, string $constraint): void {
        schemaRefuses(fn () => DB::table('retention_runs')->insert(($this->run)($row)), $constraint);
    })->with([
        'an unknown state' => [['status' => 'maybe'], 'retention_runs_status_check'],
        'finished and still running' => [['status' => 'running'], 'retention_runs_finished_check'],
        'done without an end' => [['status' => 'done', 'finished_at' => null], 'retention_runs_finished_check'],
        'more deleted than counted' => [['status' => 'done', 'deleted' => 3], 'retention_runs_counts_check'],
        'deleted by a run that only counted' => [['deleted' => 1], 'retention_runs_only_counted_check'],
        'deleted by a run the brake stopped' => [['status' => 'stopped', 'reason' => 'brake_rows', 'deleted' => 1], 'retention_runs_only_counted_check'],
        'stopped without a reason' => [['status' => 'stopped'], 'retention_runs_reason_check'],
        'released by nobody' => [['status' => 'stopped', 'reason' => 'brake_rows', 'released_at' => now()], 'retention_runs_release_check'],
        'words where one word belongs' => [['reason' => 'Name of a patient'], 'retention_runs_reason_check'],
    ]);

    it('refuses the release of a run that was never stopped', function (): void {
        schemaRefuses(fn () => DB::table('retention_runs')->insert(($this->run)($this->released)), 'retention_runs_release_check');
        DB::table('retention_runs')->insert(($this->run)([...$this->released, 'status' => 'stopped', 'reason' => 'brake_rows']));
        expect(DB::table('retention_runs')->count())->toBe(1);
    });

    it('holds one running row for each rule', function (): void {
        $running = ($this->run)(['status' => 'running', 'finished_at' => null]);
        DB::table('retention_runs')->insert($running);
        DB::table('retention_runs')->insert(['rule' => 'test.other'] + $running);
        schemaRefuses(fn () => DB::table('retention_runs')->insert($running), 'retention_runs_one_running_unique');
    });
});

describe('roles held by users (verifier round 1)', function (): void {
    it('refuses changing the account kind or login flag of a role that active users hold', function (): void {
        UserRole::factory()->code('PAT')->create(['user_id' => User::factory()->create()->id]);

        schemaRefuses(fn () => Role::query()->where('code', 'PAT')->update(['account_kind' => 'staff']), 'is held by active users');
        schemaRefuses(fn () => Role::query()->where('code', 'PAT')->update(['has_login' => false]), 'is held by active users');
        schemaAccepts(fn () => Role::query()->where('code', 'PAT')->update(['name_en' => 'Patient (renamed)']));
    });
});

describe('restoring a revoked role (verifier round 2)', function (): void {
    it('checks the role and account kind again when a revoked role comes back', function (): void {
        $doctor = User::factory()->kind('doctor')->create();
        $grant = UserRole::factory()->code('DOC')->create(['user_id' => $doctor->id]);
        $grant->update(['revoked_at' => now()]);
        Role::query()->where('code', 'DOC')->update(['account_kind' => 'staff']);

        schemaRefuses(fn () => $grant->update(['revoked_at' => null]), 'role DOC needs a staff account');
    });
});

it('has one open alarm for each service, and says of each message whom it reached (plan-WP-26 part 26g)', function (): void {
    $alarm = ['service' => 'calls', 'started_at' => now()];
    DB::table('service_alarms')->insert([$alarm + ['ended_at' => now()], ['service' => 'mail', 'ended_at' => null] + $alarm]);
    DB::table('service_alarms')->insert($alarm);
    schemaRefuses(fn () => DB::table('service_alarms')->insert($alarm), 'service_alarms_one_open_unique');

    $told = ['service_alarm_id' => DB::table('service_alarms')->where('service', 'mail')->value('id'), 'what' => 'red', 'way' => 'sms', 'outcome' => 'sent', 'told_at' => now()];
    schemaRefuses(fn () => DB::table('service_alarm_notices')->insert($told), 'service_alarm_notices_phone_check');
    schemaRefuses(fn () => DB::table('service_alarm_notices')->insert(['way' => 'letter'] + $told), 'service_alarm_notices_way_check');
    DB::table('service_alarm_notices')->insert($told + ['phone_mask' => '*******0001']);
    DB::table('service_alarms')->where('service', 'mail')->delete();
    expect(DB::table('service_alarm_notices')->count())->toBe(0);
});
