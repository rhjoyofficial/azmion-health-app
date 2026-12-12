<?php

declare(strict_types=1);

use App\Core\Audit\AuditContext;
use App\Core\Audit\AuditException;
use App\Core\Audit\AuditLogger;
use App\Core\Audit\AuditRowHash;
use App\Core\Audit\Models\AuditLog;
use App\Core\Database\Partitions;
use App\Core\Time\TestClock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Core\Audit\Fixtures\AuditSubject;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-01'));
});

/** The stored row as the database holds it, with hashes as hex and times in UTC text. */
function storedAuditRow(): object
{
    return DB::selectOne(
        "SELECT a.*, to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS occurred_utc,
                before::text AS before_text, after::text AS after_text, host(ip) AS ip_text,
                encode(row_hash, 'hex') AS row_hash_hex, row_to_json(a)::text AS whole_row
         FROM audit_logs a ORDER BY id DESC LIMIT 1",
    );
}

it('stores who did what, to which record, when, from where and why', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    app(AuditContext::class)
        ->setActorRole('ops')
        ->setActingForPersonId('0194b3a0-0000-7000-8000-0000000000dd')
        ->setDeviceSessionId('0194b3a0-0000-7000-8000-0000000000ee')
        ->setRequestId('0194b3a0-0000-7000-8000-0000000000cc');
    $subject = PlainSubject::fixture('0194b3a0-0000-7000-8000-0000000000bb');

    app(AuditLogger::class)->audit('booking.cancelled', $subject, ['status' => 'confirmed', 'fee_taka' => 500], ['status' => 'cancelled', 'fee_taka' => 0], 'patient asked');

    $row = storedAuditRow();
    expect($row->occurred_utc)->toBe('2027-01-15T06:00:00.000000Z')
        ->and($row->actor_user_id)->toBe($user->id)
        ->and($row->actor_role)->toBe('ops')
        ->and($row->acting_for_person_id)->toBe('0194b3a0-0000-7000-8000-0000000000dd')
        ->and($row->device_session_id)->toBe('0194b3a0-0000-7000-8000-0000000000ee')
        ->and($row->request_id)->toBe('0194b3a0-0000-7000-8000-0000000000cc')
        ->and($row->action)->toBe('booking.cancelled')
        ->and($row->subject_type)->toBe('plain_subjects')
        ->and($row->subject_id)->toBe('0194b3a0-0000-7000-8000-0000000000bb')
        ->and(json_decode($row->before_text, true))->toBe(['status' => 'confirmed', 'fee_taka' => 500])
        ->and(json_decode($row->after_text, true))->toBe(['status' => 'cancelled', 'fee_taka' => 0])
        ->and($row->reason)->toBe('patient asked')
        ->and($row->ip_text)->toBe('127.0.0.1');
});

it('stores a row hash that matches the row as read back', function (): void {
    app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'confirmed', 'name' => 'Karim', 'notes' => ['b' => 1, 'a' => [1.0, 'x']]]);

    $row = storedAuditRow();
    $readBack = array_merge((array) $row, ['occurred_at' => $row->occurred_utc, 'before' => $row->before_text, 'after' => $row->after_text, 'ip' => $row->ip_text]);

    expect(AuditRowHash::of($readBack))->toBe($row->row_hash_hex);
});

it('never stores a raw personal or health value, only its keyed hash', function (): void {
    $raw = ['name' => 'Rahima Begum', 'phone' => '01711000001', 'birth_date' => '1990-05-01', 'diagnosis' => 'type 2 diabetes', 'weight_kg' => 98765.4];
    $new = ['name' => 'Rahima Khatun', 'phone' => '01811000002', 'birth_date' => '1990-05-02', 'diagnosis' => 'prediabetes', 'weight_kg' => 87654.3];

    app(AuditLogger::class)->audit('person.updated', PlainSubject::fixture(), $raw, $new);

    $row = storedAuditRow();
    foreach ([...array_values($raw), ...array_values($new)] as $value) {
        expect($row->whole_row)->not->toContain((string) $value);
    }
    $key = (string) config('core.audit.hmac_key');
    expect(json_decode($row->before_text, true)['phone'])->toBe('hmac-sha256:'.hash_hmac('sha256', '01711000001', $key))
        ->and(json_decode($row->after_text, true)['weight_kg'])->toBe('hmac-sha256:'.hash_hmac('sha256', '87654.3', $key))
        ->and(app(AuditLogger::class)->hmac('01811000002'))->toBe(json_decode($row->after_text, true)['phone']);
});

it('records encrypted columns and secrets only as changed', function (): void {
    app(AuditLogger::class)->audit('consult.noted', AuditSubject::fixture(), ['notes_enc' => 'eyJpdiI6...old', 'secret_note' => 'old'], ['notes_enc' => 'eyJpdiI6...new', 'secret_note' => 'chest pain since Monday']);

    $row = storedAuditRow();
    expect(json_decode($row->after_text, true))->toBe(['notes_enc' => '<changed>', 'secret_note' => '<changed>'])
        ->and($row->whole_row)->not->toContain('chest pain')
        ->and($row->whole_row)->not->toContain('eyJpdiI6');
});

it('keeps a missing value as null and writes null when no field is given', function (): void {
    app(AuditLogger::class)->audit('person.created', PlainSubject::fixture(), [], ['phone' => null]);

    $row = storedAuditRow();
    expect($row->before_text)->toBeNull()
        ->and(json_decode($row->after_text, true))->toBe(['phone' => null]);
});

it('records a system job with no actor', function (): void {
    app(AuditLogger::class)->audit('booking.expired', PlainSubject::fixture(), ['status' => 'held'], ['status' => 'expired']);

    expect(storedAuditRow()->actor_user_id)->toBeNull();
});

it('refuses to write without an audit key, or with the app key', function (?string $key): void {
    config(['core.audit.hmac_key' => $key ?? config('app.key')]);

    expect(fn () => app(AuditLogger::class)->audit('person.updated', PlainSubject::fixture(), ['phone' => '01711000001']))
        ->toThrow(AuditException::class)
        ->and(DB::table('audit_logs')->count())->toBe(0);
})->with(['missing' => [''], 'too short' => ['short-key'], 'same as APP_KEY' => [null]]);

it('refuses a record that has no uuid key yet', function (): void {
    $unsaved = new PlainSubject;

    expect(fn () => app(AuditLogger::class)->audit('person.created', $unsaved))
        ->toThrow(AuditException::class, 'has no uuid key');
});

it('rolls back with the change it records', function (): void {
    try {
        DB::transaction(function (): void {
            app(AuditLogger::class)->audit('booking.cancelled', PlainSubject::fixture(), ['status' => 'confirmed'], ['status' => 'cancelled']);

            throw new RuntimeException('the change failed');
        });
    } catch (RuntimeException) {
    }

    expect(DB::table('audit_logs')->count())->toBe(0);
});

it('cannot be written or deleted through the read model', function (): void {
    app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'held']);
    $log = AuditLog::query()->firstOrFail();

    expect($log->after)->toBe(['status' => 'held'])
        ->and(fn () => $log->forceFill(['action' => 'x'])->save())->toThrow(AuditException::class)
        ->and(fn () => $log->delete())->toThrow(AuditException::class);
});
