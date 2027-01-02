<?php

declare(strict_types=1);

use App\Core\Audit\AuditLogger;
use App\Core\Database\Partitions;
use App\Core\Notify\Models\MessageLog;
use App\Core\Time\TestClock;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Education\Models\HealthVideoEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SmallAccount;
use Tests\Unit\Core\Audit\Fixtures\PlainSubject;

/*
 * Monthly partitions (spec/02, F7). The test clock sits in 2031, far past the months the migration made,
 * so every partition asserted here is made by the tool under test.
 */

it('creates this month and the months ahead for every configured table, once', function (): void {
    TestClock::install('2031-05-20 10:00:00');
    $partitions = app(Partitions::class);

    $created = $partitions->ensureAll(3);

    foreach (['audit_logs', 'access_logs', 'call_quality_stats', 'message_logs'] as $table) {
        foreach (['2031_05', '2031_06', '2031_07', '2031_08'] as $month) {
            expect($created)->toContain("{$table}_{$month}");
        }
        expect($created)->not->toContain("{$table}_2031_09")->not->toContain("{$table}_2031_04");
    }
    expect($partitions->ensureAll(3))->toBe([]);
});

it('runs as core:partitions and says what it made', function (): void {
    TestClock::install('2031-05-20 10:00:00');

    $this->artisan('core:partitions', ['--months' => 1])
        ->expectsOutputToContain('Created audit_logs_2031_05')
        ->expectsOutputToContain('Created access_logs_2031_06')
        ->expectsOutputToContain('Created call_quality_stats_2031_05')
        ->expectsOutputToContain('Created message_logs_2031_06')
        ->assertSuccessful();
    $this->artisan('core:partitions', ['--months' => 1])
        ->expectsOutputToContain('All partitions already exist.')
        ->assertSuccessful();
});

// Finding 54: on a server the app owns no table, and the monthly run must not fail every month over what only the owner can do.
it('ends well for an account that owns nothing when every month is there', function (): void {
    TestClock::install('2031-05-20 10:00:00');
    app(Partitions::class)->ensureAll(24);
    SmallAccount::stepIn(SmallAccount::make());

    $this->artisan('core:partitions')->expectsOutputToContain('All partitions already exist.')->assertSuccessful();
});

it('makes nothing for an account that owns nothing, says which month is missing and who can make it, and ends well', function (): void {
    TestClock::install('2031-05-20 10:00:00');
    SmallAccount::stepIn(SmallAccount::make());

    $this->artisan('core:partitions')
        ->expectsOutputToContain('audit_logs_2031_05')
        ->expectsOutputToContain('dc run --rm owner php artisan core:partitions --months=24')
        ->doesntExpectOutputToContain('All partitions already exist.')
        ->assertSuccessful();

    expect(DB::scalar("SELECT to_regclass('audit_logs_2031_05')"))->toBeNull();
});

it('bounds each month in UTC and puts a row on either side of midnight in its own month', function (): void {
    $clock = TestClock::install('2027-01-31 23:59:59.999');
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));

    app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'held']);
    $clock->set('2027-02-01 00:00:00');
    app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'held']);

    $rows = DB::select("SELECT to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.MS') AS at, tableoid::regclass::text AS part FROM audit_logs ORDER BY occurred_at");
    expect(array_map(fn ($r) => [$r->at, $r->part], $rows))->toBe([
        ['2027-01-31 23:59:59.999', 'audit_logs_2027_01'],
        ['2027-02-01 00:00:00.000', 'audit_logs_2027_02'],
    ]);
});

it('puts a call quality minute and a message log on either side of a UTC month end in its own month', function (): void {
    foreach (['call_quality_stats', 'message_logs'] as $table) {
        app(Partitions::class)->ensure($table, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-02-01'));
    }

    // call_quality_stats is keyed on the whole UTC minute; message_logs on created_at to the microsecond.
    foreach (['2027-01-31 23:59:00+00', '2027-02-01 00:00:00+00'] as $minute) {
        CallQualityStat::factory()->create(['minute' => CarbonImmutable::parse($minute)]);
    }
    foreach (['2027-01-31 23:59:59.999999+00', '2027-02-01 00:00:00+00'] as $at) {
        MessageLog::factory()->create(['created_at' => CarbonImmutable::parse($at)]);
    }

    $stats = DB::select("SELECT to_char(minute AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI') AS at, tableoid::regclass::text AS part FROM call_quality_stats ORDER BY minute");
    $logs = DB::select("SELECT to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS at, tableoid::regclass::text AS part FROM message_logs ORDER BY created_at");
    expect(array_map(fn ($r) => [$r->at, $r->part], $stats))->toBe([
        ['2027-01-31 23:59', 'call_quality_stats_2027_01'],
        ['2027-02-01 00:00', 'call_quality_stats_2027_02'],
    ])->and(array_map(fn ($r) => [$r->at, $r->part], $logs))->toBe([
        ['2027-01-31 23:59:59.999999', 'message_logs_2027_01'],
        ['2027-02-01 00:00:00.000000', 'message_logs_2027_02'],
    ]);
});

it('puts a health video event on either side of a UTC month end in its own month, and gives a new partition its BRIN index and append-only trigger (WP-05)', function (): void {
    app(Partitions::class)->ensure('health_video_events', CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-06-01'));
    foreach (['2031-05-31 23:59:59.999999+00', '2031-06-01 00:00:00+00'] as $at) {
        HealthVideoEvent::factory()->create(['occurred_at' => CarbonImmutable::parse($at)]);
    }

    $events = DB::select("SELECT to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') AS at, tableoid::regclass::text AS part FROM health_video_events WHERE occurred_at >= '2031-05-01' ORDER BY occurred_at");
    $triggers = DB::table('pg_trigger')->whereRaw("tgrelid = 'health_video_events_2031_05'::regclass")->pluck('tgname')->all();
    $indexes = DB::table('pg_indexes')->where('tablename', 'health_video_events_2031_05')->pluck('indexdef')->implode("\n");

    expect(array_map(fn ($r) => [$r->at, $r->part], $events))->toBe([
        ['2031-05-31 23:59:59.999999', 'health_video_events_2031_05'],
        ['2031-06-01 00:00:00.000000', 'health_video_events_2031_06'],
    ])->and($triggers)->toContain('health_video_events_append_only')
        ->and($indexes)->toContain('USING brin (occurred_at)')
        ->and($indexes)->toContain('(id, occurred_at)');
});

it('has no default partition, so a row for a month without one is refused loudly', function (): void {
    TestClock::install('2040-01-15 06:00:00');

    expect(fn () => DB::transaction(fn () => app(AuditLogger::class)->audit('booking.created', PlainSubject::fixture(), [], ['status' => 'held'])))
        ->toThrow(QueryException::class, 'no partition of relation "audit_logs" found for row');

    $defaults = DB::selectOne("SELECT count(*) AS n FROM pg_partitioned_table p JOIN pg_class c ON c.oid = p.partrelid WHERE c.relname IN ('audit_logs', 'access_logs', 'notifications', 'call_quality_stats', 'message_logs', 'health_video_events') AND p.partdefid <> 0");
    expect($defaults->n)->toBe(0);
});

it('gives a new partition the indexes and the append-only trigger of its table', function (): void {
    app(Partitions::class)->ensure('audit_logs', CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-05-01'));

    $triggers = DB::table('pg_trigger')->whereRaw("tgrelid = 'audit_logs_2031_05'::regclass")->pluck('tgname')->all();
    $indexes = DB::table('pg_indexes')->where('tablename', 'audit_logs_2031_05')->pluck('indexdef')->implode("\n");

    expect($triggers)->toContain('audit_logs_append_only')
        ->and($indexes)->toContain('USING brin (occurred_at)')
        ->and($indexes)->toContain('(subject_type, subject_id, occurred_at DESC)')
        ->and($indexes)->toContain('(actor_user_id, occurred_at DESC)');
});

it('gives a new call quality or message log partition the indexes of its table', function (string $table, array $expected): void {
    app(Partitions::class)->ensure($table, CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-05-01'));

    $indexes = DB::table('pg_indexes')->where('tablename', "{$table}_2031_05")->pluck('indexdef')->implode("\n");

    foreach ($expected as $definition) {
        expect($indexes)->toContain($definition);
    }
})->with([
    'call_quality_stats' => ['call_quality_stats', [
        'UNIQUE INDEX', '(id, minute)', '(call_participant_id, minute)', '(consult_id, minute)',
    ]],
    'message_logs' => ['message_logs', ['UNIQUE INDEX', '(id, created_at)', '(to_hash, created_at DESC)']],
]);

it('gives every new partition its own TRUNCATE refusal (statement triggers are not cloned)', function (string $table): void {
    app(Partitions::class)->ensure($table, CarbonImmutable::parse('2031-05-01'), CarbonImmutable::parse('2031-05-01'));

    expect(fn () => DB::transaction(fn () => DB::statement("TRUNCATE {$table}_2031_05")))
        ->toThrow(QueryException::class, "table {$table}_2031_05: TRUNCATE refused");
})->with(['audit_logs', 'access_logs', 'notifications', 'call_quality_stats', 'message_logs', 'health_video_events']);

it('leaves no partition of any partitioned table without its TRUNCATE refusal', function (): void {
    TestClock::install('2031-05-20 10:00:00');
    app(Partitions::class)->ensureAll(1);

    $unguarded = DB::select(<<<'SQL'
        SELECT c.relname AS name
        FROM pg_inherits i
        JOIN pg_class c ON c.oid = i.inhrelid
        JOIN pg_class parent ON parent.oid = i.inhparent
        JOIN pg_partitioned_table p ON p.partrelid = parent.oid
        WHERE NOT EXISTS (
            SELECT 1 FROM pg_trigger t
            WHERE t.tgrelid = c.oid AND NOT t.tgisinternal
              AND (t.tgtype & 32) <> 0
              AND t.tgfoid = 'core_refuse_change'::regproc
        )
        ORDER BY 1
        SQL);

    expect(DB::scalar('SELECT count(*) FROM pg_inherits'))->toBeGreaterThan(10)
        ->and(array_column($unguarded, 'name'))->toBe([]);
});

it('refuses a table that is not partitioned, a bad name and a backwards range', function (string $table, string $from, string $to, string $message): void {
    expect(fn () => app(Partitions::class)->ensure($table, CarbonImmutable::parse($from), CarbonImmutable::parse($to)))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'plain table' => ['users', '2031-05-01', '2031-05-01', 'not a partitioned table'],
    'injection' => ['audit_logs"; DROP TABLE users; --', '2031-05-01', '2031-05-01', 'not a valid table name'],
    'backwards' => ['audit_logs', '2031-06-01', '2031-05-01', 'ends before it starts'],
]);

it('names a partition after its table and UTC month', function (): void {
    expect(Partitions::nameFor('audit_logs', CarbonImmutable::parse('2027-02-01 03:00:00', 'Asia/Dhaka')))
        ->toBe('audit_logs_2027_01');
});

/*
 * plan-WP-15 decision 40: a month leaves when it is wholly over and holds no row any more.
 */

function months(string $table): array
{
    return DB::table('pg_inherits')->whereRaw('inhparent = ?::regclass', [$table])->selectRaw('inhrelid::regclass::text AS name')->orderBy('name')->pluck('name')->all();
}

it('drops the months that are over and empty, and no other', function (): void {
    TestClock::install('2027-04-15 06:00:00');
    $partitions = app(Partitions::class);
    $partitions->ensure('message_logs', CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-05-01'));
    MessageLog::factory()->create(['created_at' => CarbonImmutable::parse('2027-01-31 23:59:59.999999+00')]);

    expect($partitions->dropEmptyBefore('message_logs', CarbonImmutable::parse('2027-02-28 23:59:59.999999+00')))->toBe(['message_logs_2026_12'])
        ->and(months('message_logs'))->toContain('message_logs_2027_01')->toContain('message_logs_2027_02')
        // The first moment of March: February is over now.
        ->and($partitions->dropEmptyBefore('message_logs', CarbonImmutable::parse('2027-03-01 00:00:00+00')))->toBe(['message_logs_2027_02'])
        ->and(months('message_logs'))->toContain('message_logs_2027_01')->toContain('message_logs_2027_03')
        ->and(DB::scalar("SELECT to_regclass('message_logs_2027_02') IS NULL"))->toBeTrue()
        ->and(DB::table('message_logs')->count())->toBe(1);
});

it('leaves a table alone that is no month of ours, and refuses one without months', function (): void {
    TestClock::install('2027-04-15 06:00:00');
    DB::statement("CREATE TABLE message_logs_by_hand PARTITION OF message_logs FOR VALUES FROM ('2020-01-01 00:00:00+00') TO ('2020-02-01 00:00:00+00')");
    app(Partitions::class)->dropEmptyBefore('message_logs', CarbonImmutable::parse('2027-01-01 00:00:00+00'));

    expect(months('message_logs'))->toContain('message_logs_by_hand')
        ->and(fn () => app(Partitions::class)->dropEmptyBefore('users', CarbonImmutable::now()))->toThrow(InvalidArgumentException::class);
});

/*
 * On a server the app works with an account that owns no table (infra/server/postgres/runtime-account.sql), and only an owner may make a month or
 * take one away. The nightly clean-up must not break on it, and a month that is there needs nobody's leave.
 */
it('leaves an empty month standing and does not fail when its account does not own the table', function (): void {
    TestClock::install('2027-04-15 06:00:00');
    $partitions = app(Partitions::class);
    $partitions->ensure('message_logs', CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-05-01'));
    DB::statement('CREATE ROLE dorodi_runtime_try NOLOGIN');
    DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO dorodi_runtime_try');

    DB::statement('SET LOCAL ROLE dorodi_runtime_try');
    $dropped = $partitions->dropEmptyBefore('message_logs', CarbonImmutable::parse('2027-02-28 23:59:59.999999+00'));
    $made = $partitions->ensure('message_logs', CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-05-01'));
    DB::statement('RESET ROLE');

    expect($dropped)->toBe([])
        ->and($made)->toBe([])
        ->and(months('message_logs'))->toContain('message_logs_2026_12');
});
