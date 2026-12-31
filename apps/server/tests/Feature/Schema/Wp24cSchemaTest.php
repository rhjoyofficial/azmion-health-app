<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\Consult;
use App\Modules\Foundation\Models\OtpCode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IndexPlan;

/*
 * What the database itself holds about a session of a health worker (plan-WP-24 "Database first", migration 024020): one code opens one
 * session, one patient has one open session, whose it is and how long it lasts never changes, and an end is an end.
 */

const WP24C_MIGRATION = 'migrations/2026_12_31_024020_guard_assist_sessions.php';

/** @param array<string, mixed> $values */
function wp24c_set(AssistSession $session, array $values): Closure
{
    return fn () => AssistSession::query()->whereKey($session->id)->update($values);
}

/** @return array<string, mixed> */
function wp24c_end(string $by = 'worker', string $status = 'closed'): array
{
    return ['status' => $status, 'closed_at' => CarbonImmutable::now(), 'closed_by' => $by];
}

describe('one patient, one open session', function (): void {
    it('refuses a second open session of one patient, also with another worker', function (): void {
        $open = AssistSession::factory()->create();

        schemaRefuses(fn () => AssistSession::factory()->create(['person_id' => $open->person_id]), 'assist_sessions_one_open_unique');
        AssistSession::query()->whereKey($open->id)->update(wp24c_end('newer'));
        schemaAccepts(fn () => AssistSession::factory()->create(['person_id' => $open->person_id]));
    });

    it('lets one worker help two patients', function (): void {
        $open = AssistSession::factory()->create();

        schemaAccepts(fn () => AssistSession::factory()->create(['health_worker_user_id' => $open->health_worker_user_id]));
    });
});

describe('the code', function (): void {
    it('opens one session only', function (): void {
        $open = AssistSession::factory()->create();

        schemaRefuses(fn () => AssistSession::factory()->create(['health_worker_user_id' => $open->health_worker_user_id, 'code_id' => $open->code_id, 'phone_hash' => $open->phone_hash]), 'assist_sessions_code_id_unique');
    });

    it('is used up, made for this, sent to the number of the session and asked for by its worker', function (array $code, bool $sameNumber, bool $sameWorker): void {
        [$worker, $another] = User::factory()->kind('staff')->count(2)->create()->all();
        $purpose = $code['purpose'] ?? 'assist_session';
        $row = OtpCode::factory()->create(['purpose' => $purpose, 'consumed_at' => CarbonImmutable::now(), 'asked_by_user_id' => match (true) {
            $purpose === 'sign_in' => null,
            $sameWorker => $worker->id,
            default => $another->id,
        }, ...$code]);
        $number = $sameNumber ? $row->phone_hash : random_bytes(32);

        schemaRefuses(fn () => AssistSession::factory()->create(['health_worker_user_id' => $worker->id, 'code_id' => $row->id, 'phone_hash' => $number]),
            'the code that opens it is not the one of this number');
    })->with([
        'not used up' => [['consumed_at' => null], true, true],
        'made for something else' => [['purpose' => 'sign_in'], true, true],
        'sent to another number' => [[], false, true],
        'asked for by another worker' => [[], true, false],
        'a sign-up of a look-up' => [['purpose' => 'sign_up'], true, true],
    ]);

    it('is the code of the sign-up for a patient registered here, when this worker began it', function (): void {
        [$worker, $another] = User::factory()->kind('staff')->count(2)->create()->all();
        $session = fn (?User $asked) => function () use ($worker, $asked) {
            $row = OtpCode::factory()->create(['purpose' => 'sign_up', 'consumed_at' => CarbonImmutable::now(), 'asked_by_user_id' => $asked?->id]);

            return AssistSession::factory()->registeredHere()->create(['health_worker_user_id' => $worker->id, 'code_id' => $row->id, 'phone_hash' => $row->phone_hash]);
        };

        schemaRefuses($session($another), 'the code that opens it is not the one of this number');
        schemaRefuses($session(null), 'the code that opens it is not the one of this number');
        schemaAccepts($session($worker));
    });

    it('names who asked where a worker asks, may name them at a sign-up, and never anywhere else', function (): void {
        $staff = User::factory()->kind('staff')->create()->id;
        $code = fn (string $purpose, ?string $by) => fn () => OtpCode::factory()->create(['purpose' => $purpose, 'asked_by_user_id' => $by]);

        foreach (['assist_session', 'consent_proof'] as $purpose) {
            schemaAccepts($code($purpose, $staff));
            schemaRefuses($code($purpose, null), 'otp_codes_asked_by_check');
        }
        schemaAccepts($code('sign_up', $staff));
        schemaAccepts($code('sign_up', null));
        foreach (['sign_in', 'staff_sign_in', 'new_device', 'pin_reset', 'phone_change_old', 'phone_change_new', 'caregiver_invite', 'phone_move_new', 'doctor_sign_up', 'alarm_phone'] as $purpose) {
            schemaRefuses($code($purpose, $staff), 'otp_codes_asked_by_check');
            schemaAccepts($code($purpose, null));
        }
        schemaRefuses($code('assist_session', '01942a2f-7f00-7000-8000-00000000000a'), 'otp_codes_asked_by_user_id_foreign');
    });

    it('says what the yes is to, at a sign-up that a worker began and nowhere else', function (): void {
        $staff = User::factory()->kind('staff')->create()->id;
        $code = fn (string $purpose, ?string $by, ?string $asksFor) => fn () => OtpCode::factory()->create(['purpose' => $purpose, 'asked_by_user_id' => $by, 'asks_for' => $asksFor]);

        foreach (['register', 'family'] as $asksFor) {
            schemaAccepts($code('sign_up', $staff, $asksFor));
            schemaRefuses($code('sign_up', null, $asksFor), 'otp_codes_asks_for_check');
            schemaRefuses($code('assist_session', $staff, $asksFor), 'otp_codes_asks_for_check');
        }
        schemaRefuses($code('sign_up', $staff, 'anything'), 'otp_codes_asks_for_check');
    });

    it('is needed for a session that a look-up opened, not for a patient registered here', function (): void {
        schemaRefuses(fn () => AssistSession::factory()->create(['code_id' => null]), 'the code that opens it is not the one of this number');
        schemaAccepts(fn () => AssistSession::factory()->registeredHere()->create());
    });

    it('may be cleared away later, and the session stays', function (): void {
        $open = AssistSession::factory()->create();

        OtpCode::query()->whereKey($open->code_id)->delete();

        expect($open->refresh()->code_id)->toBeNull()->and($open->status)->toBe('open');
    });

    it('always has the number it went to', function (): void {
        schemaRefuses(fn () => AssistSession::factory()->registeredHere()->create(['phone_hash' => null]), 'phone_hash');
        schemaRefuses(fn () => AssistSession::factory()->registeredHere()->create(['phone_hash' => 'short']), 'assist_sessions_phone_hash_check');
    });
});

describe('the worker', function (): void {
    it('is one of our people', function (): void {
        schemaRefuses(fn () => AssistSession::factory()->create(['health_worker_user_id' => User::factory()->kind('patient')->withPhone()->create()->id]), 'only a login of our staff helps a patient');
    });

    it('never helps themselves, also not through their own login as a patient', function (): void {
        $worker = User::factory()->kind('staff')->withPhone()->create();
        $own = User::factory()->kind('patient')->withPhone()->create();
        DB::update('UPDATE users SET phone_hash = (SELECT w.phone_hash FROM users w WHERE w.id = ?), phone_enc = (SELECT w.phone_enc FROM users w WHERE w.id = ?) WHERE id = ?', [$worker->id, $worker->id, $own->id]);
        $self = Person::factory()->create(['user_id' => $own->id]);

        schemaRefuses(fn () => AssistSession::factory()->create(['health_worker_user_id' => $worker->id, 'person_id' => $self->id]), 'nobody opens a session with themselves');
    });
});

describe('what never changes', function (): void {
    it('keeps worker, person, number, way and times', function (string $column, Closure $value): void {
        $open = AssistSession::factory()->create();

        schemaRefuses(wp24c_set($open, [$column => $value()]), 'whose it is, how it was opened and how long it lasts never change');
    })->with([
        'worker' => ['health_worker_user_id', fn () => User::factory()->kind('staff')->create()->id],
        'person' => ['person_id', fn () => Person::factory()->create()->id],
        'number' => ['phone_hash', fn () => DB::raw("decode(repeat('ab', 32), 'hex')")],
        'way' => ['opened_by', fn () => 'registered_here'],
        'code' => ['code_id', fn () => OtpCode::factory()->create()->id],
        'time of the code' => ['code_verified_at', fn () => CarbonImmutable::now()->addMinutes(5)],
        'end' => ['expires_at', fn () => CarbonImmutable::now()->addDay()],
        'beginning' => ['created_at', fn () => CarbonImmutable::now()->subDay()],
    ]);

    it('takes one booking, once', function (): void {
        $open = AssistSession::factory()->create();
        [$first, $second] = Booking::factory()->count(2)->create(['person_id' => $open->person_id])->all();

        schemaAccepts(wp24c_set($open, ['booking_id' => $first->id]));
        schemaRefuses(wp24c_set($open, ['booking_id' => $second->id]), 'its booking and its consult are set once');
        schemaRefuses(wp24c_set($open, ['booking_id' => null]), 'its booking and its consult are set once');
    });

    it('takes only a booking and a consult of this patient', function (): void {
        $open = AssistSession::factory()->create();

        schemaRefuses(wp24c_set($open, ['booking_id' => Booking::factory()->create()->id]), 'its booking and its consult belong to its patient');
        schemaRefuses(wp24c_set($open, ['consult_id' => Consult::factory()->create()->id]), 'its booking and its consult belong to its patient');
    });
});

describe('the end', function (): void {
    it('is final, whoever ended it', function (string $by, string $status): void {
        $session = AssistSession::factory()->create();
        schemaAccepts(wp24c_set($session, wp24c_end($by, $status)));

        schemaRefuses(wp24c_set($session, ['status' => 'open', 'closed_at' => null, 'closed_by' => null]), 'it has ended and stays so');
        schemaRefuses(wp24c_set($session, ['closed_by' => 'consult', 'status' => 'closed']), 'it has ended and stays so');
        schemaRefuses(wp24c_set($session, ['booking_id' => Booking::factory()->create(['person_id' => $session->person_id])->id]), 'it has ended and stays so');
        schemaAccepts(wp24c_set($session, ['updated_at' => CarbonImmutable::now()->addMinute()]));
    })->with([['worker', 'closed'], ['patient', 'closed'], ['newer', 'closed'], ['time', 'expired']]);

    it('says when and by whom, and only an end does', function (array $values, string $constraint): void {
        $session = AssistSession::factory()->create();

        schemaRefuses(wp24c_set($session, $values), $constraint);
    })->with([
        'no time' => [['status' => 'closed', 'closed_by' => 'worker'], 'assist_sessions_stopped_check'],
        'nobody' => [fn () => ['status' => 'closed', 'closed_at' => CarbonImmutable::now()], 'assist_sessions_stopped_check'],
        'open and ended' => [fn () => ['closed_at' => CarbonImmutable::now(), 'closed_by' => 'worker'], 'assist_sessions_stopped_check'],
        'over by time but closed' => [fn () => wp24c_end('time'), 'assist_sessions_stopped_check'],
        'over, but by the worker' => [fn () => wp24c_end('worker', 'expired'), 'assist_sessions_stopped_check'],
        'a word nobody knows' => [fn () => wp24c_end('doctor'), 'assist_sessions_closed_by_check'],
    ]);

    it('lies after the beginning', function (): void {
        schemaRefuses(fn () => AssistSession::factory()->create(['expires_at' => CarbonImmutable::now()->subHour()]), 'assist_sessions_times_check');
    });
});

it('finds the sessions of a worker, and those that are over, by an index', function (): void {
    AssistSession::factory()->create();

    expect(IndexPlan::of('SELECT id FROM assist_sessions WHERE health_worker_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20', [User::factory()->create()->id]))->toContain('assist_sessions_worker_index')
        ->and(IndexPlan::of("SELECT id FROM assist_sessions WHERE status = 'open' AND expires_at <= now() ORDER BY expires_at LIMIT 100", []))->toContain('assist_sessions_ends_index');
});

it('goes back and comes again', function (): void {
    $migration = require database_path(WP24C_MIGRATION);

    $migration->down();
    expect(Schema::hasColumn('assist_sessions', 'phone_hash'))->toBeFalse()->and(Schema::hasColumn('assist_sessions', 'code_id'))->toBeFalse()
        ->and(Schema::hasColumn('otp_codes', 'asked_by_user_id'))->toBeFalse()
        ->and(Schema::hasColumn('otp_codes', 'asks_for'))->toBeFalse()
        ->and(DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'assist_sessions_one_open_unique'"))->toContain('(health_worker_user_id, person_id)')
        ->and(DB::scalar("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'assist_sessions'::regclass AND NOT tgisinternal"))->toBe(0);

    $migration->up();
    expect(DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'assist_sessions_one_open_unique'"))->toContain('(person_id)');
    schemaAccepts(fn () => AssistSession::factory()->create());
});
