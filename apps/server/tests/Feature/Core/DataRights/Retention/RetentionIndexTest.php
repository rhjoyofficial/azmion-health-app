<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use App\Core\DataRights\ErasureRun;
use App\Core\DataRights\Retention\RetentionRules;
use App\Core\DataRights\Retention\RetentionTerm;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Models\Person;
use App\Modules\Admin\Models\Incident;
use App\Modules\Booking\Models\AssistSession;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Models\CallQualityStat;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Education\Jobs\CleanVideoFilesJob;
use App\Modules\Education\Models\HealthVideoEvent;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Foundation\Jobs\PruneAuthRecords;
use App\Modules\Foundation\Models\AuthEvent;
use App\Modules\Foundation\Models\DeviceSession;
use App\Modules\Foundation\Models\FraudSignal;
use App\Modules\Foundation\Models\ServiceCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\HelperFixtures;
use Tests\Support\IncidentFixtures;
use Tests\Support\IndexPlan;

/* The questions of the night, in tables with 200,000 rows of which a hundred are over. Backup runs are some thousands at most and are not here. */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot('2027-06-01 20:00:00');
});

const W25I_PLAN = '/(Index Scan using|Index Only Scan using|Bitmap Index Scan on) ';

/**
 * This row 200,000 times: every 2,000th twenty years old, the others of the last month.
 *
 * @param  list<string>  $moments  the columns that say how old it is
 */
function w25i_fill(string $table, string $id, array $moments, string $more = ''): void
{
    $set = implode(', ', array_map(static fn (string $column): string => "'{$column}', at.moment", $moments));
    DB::statement("INSERT INTO {$table} SELECT filled.* FROM {$table} one
        CROSS JOIN (SELECT CASE WHEN n % 2000 = 0 THEN timestamptz '2007-01-01' ELSE timestamptz '2027-05-31' - n * interval '10 seconds' END AS moment FROM generate_series(1, 200000) n) at
        CROSS JOIN LATERAL jsonb_populate_record(one, jsonb_build_object('id', uuidv7(), {$set} {$more})) filled WHERE one.id = ?", [$id]);
    DB::statement('ANALYZE '.$table);
}

/** @return list<array{string, array<int, mixed>}> the different questions this work asks for the rows that are over; what it deletes comes back */
function w25i_asked(string $table, callable $work): array
{
    $asked = [];
    DB::listen(function (QueryExecuted $query) use (&$asked, $table): void {
        // Not the ones that read a portion again by its ids.
        $sql = str_replace('"', '', $query->sql);
        if (preg_match("/^SELECT .*FROM {$table} (as )?old/si", $sql) === 1 && preg_match('/old\.id = /', $sql) === 0) {
            $asked[$query->sql] ??= [$query->sql, $query->bindings];
        }
    });
    DB::beginTransaction();
    $work();
    DB::rollBack();

    return array_values($asked);
}

/** @return list<array{string, array<int, mixed>}> */
function w25i_ofRule(string $rule, string $table): array
{
    $of = app(RetentionRules::class)->all()[$rule];
    $term = new RetentionTerm($of->setting(), app(SettingsService::class)->int($of->setting()), app(Clock::class)->now());
    $asked = w25i_asked($table, function () use ($of, $term): void {
        $of->count($term);
        $of->sweep($term, new ErasureRun('retention', $of->setting(), '1', (string) Str::uuid7()), null, 500);
    });
    expect($asked)->toHaveCount(2);

    return $asked;
}

/** @param  array{string, array<int, mixed>}  $query */
function w25i_plan(array $query): string
{
    IndexPlan::of(...$query);
    // The night takes its portions in the order of their ids: a few old rows are sorted, which is what it should do.
    DB::statement('SET LOCAL enable_sort = on');

    return collect(DB::select('EXPLAIN '.$query[0], $query[1]))->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
}

/**
 * With the index, also when only its bitmap may be read, and not without it: then the plan really is about this index.
 *
 * @param  list<array{string, array<int, mixed>}>  $asked
 */
function w25i_expect(array $asked, string $index): void
{
    foreach ($asked as $query) {
        expect(w25i_plan($query))->toMatch(W25I_PLAN.$index.'\b/');
    }
    DB::statement('SET LOCAL enable_indexscan = off');
    DB::statement('SET LOCAL enable_indexonlyscan = off');
    foreach ($asked as $query) {
        expect(w25i_plan($query))->toMatch(W25I_PLAN.$index.'\b/');
    }
    DB::statement('SET LOCAL enable_indexscan = on');
    DB::statement('SET LOCAL enable_indexonlyscan = on');
    DB::statement('DROP INDEX '.$index);
    foreach ($asked as $query) {
        expect(w25i_plan($query))->not->toMatch(W25I_PLAN.$index.'\b/');
    }
}

it('finds what is over by an index', function (string $rule, string $table, array $moments, string $index, Closure $one): void {
    w25i_fill($table, (string) $one()->id, $moments);

    w25i_expect(w25i_ofRule($rule, $table), $index);
})->with([
    'devices' => ['foundation.devices', 'device_sessions', ['revoked_at'], 'device_sessions_revoked_index',
        fn (): DeviceSession => DeviceSession::factory()->create(['user_id' => AccessFixtures::staff(['OPS'])->id, 'created_at' => '2006-01-01 00:00:00+00', 'revoked_at' => '2027-05-01 00:00:00+00'])],
    'service checks' => ['foundation.service_checks', 'service_checks', ['checked_at'], 'service_checks_checked_index', fn (): ServiceCheck => ServiceCheck::factory()->create()],
    'signs of misuse' => ['foundation.fraud_signals', 'fraud_signals', ['last_at', 'reviewed_at'], 'fraud_signals_over_index',
        fn (): FraudSignal => FraudSignal::factory()->create(['status' => 'dismissed', 'created_at' => '2006-01-01 00:00:00+00', 'reviewed_by' => AccessFixtures::staff(['ADM'])->id,
            'reviewed_at' => '2027-05-01 00:00:00+00', 'decided_note' => 'One family on one phone', 'quiet_until' => '2027-06-01 00:00:00+00'])],
    'looks at a recording' => ['calls.recording_views', 'recording_access_logs', ['started_at'], 'recording_access_logs_started_index', function (): RecordingAccessLog {
        $consult = Consult::factory()->inProgress()->create(['booking_id' => Booking::factory()->create()->id]);

        return RecordingAccessLog::factory()->create(['recording_id' => Recording::factory()->create(['consult_id' => $consult->id])->id]);
    }],
]);

it('finds the sign-ins that are over by an index', function (): void {
    $one = AuthEvent::query()->create(['event' => 'pin_failed', 'factor' => 'pin', 'occurred_at' => '2027-05-01 00:00:00+00', 'user_id' => AccessFixtures::staff(['OPS'])->id]);
    w25i_fill('auth_events', (string) $one->id, ['occurred_at']);
    $asked = w25i_asked('auth_events', fn () => app()->call((new PruneAuthRecords)->handle(...)));
    expect($asked)->toHaveCount(1);

    w25i_expect($asked, 'auth_events_occurred_at_index');
});

it('finds what is over by an index, also where a new row cannot be made old', function (string $rule, string $table, string $index, string $more, Closure $one): void {
    DB::statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
    w25i_fill($table, (string) $one()->id, ['closed_at'], $more);

    w25i_expect(w25i_ofRule($rule, $table), $index);
})->with([
    'the help of health workers' => ['booking.assist_sessions', 'assist_sessions', 'assist_sessions_closed_index', ", 'code_id', null", fn (): AssistSession => HelperFixtures::session(HelperFixtures::worker(), Person::factory()->create(),
        ['status' => 'closed', 'created_at' => '2006-01-01 00:00:00+00', 'expires_at' => '2027-06-01 00:00:00+00', 'closed_at' => '2027-05-01 00:00:00+00', 'closed_by' => 'patient'])],
    'incidents' => ['admin.incidents', 'incidents', 'incidents_closed_index', ", 'number', uuidv7()::text", fn (): Incident => IncidentFixtures::closed(AccessFixtures::staff(['ML']))],
]);

it('finds the reports of videos that are over by an index', function (): void {
    // A report begins open; these are made as they stand years later.
    DB::statement('ALTER TABLE health_video_reports DISABLE TRIGGER health_video_reports_guard');
    $one = HealthVideoReport::factory()->create(['created_at' => '2006-01-01 00:00:00+00', 'status' => 'dismissed', 'handled_by' => AccessFixtures::staff(['OPS'])->id, 'handled_at' => '2027-05-01 00:00:00+00']);
    w25i_fill('health_video_reports', (string) $one->id, ['handled_at']);
    $asked = w25i_asked('health_video_reports', fn () => app()->call((new CleanVideoFilesJob('reports'))->handle(...)));
    expect($asked)->toHaveCount(1);

    w25i_expect($asked, 'health_video_reports_handled_index');
});

it('reads only the months that are over', function (string $rule, string $table, string $moment, Closure $one): void {
    foreach (['2024-01-10', '2027-05-10'] as $day) {
        app(Partitions::class)->ensure($table, CarbonImmutable::parse($day), CarbonImmutable::parse($day));
    }
    $one();

    foreach (w25i_ofRule($rule, $table) as $query) {
        expect(IndexPlan::of(...$query))->not->toMatch('/'.$table.'_(p|y)?2027_?05/');
    }
    expect(IndexPlan::of("SELECT id FROM {$table} WHERE {$moment} < ?", ['2028-01-01 00:00:00+00']))->toMatch('/'.$table.'_(p|y)?2027_?05/');
})->with([
    'the numbers of the line' => ['calls.quality', 'call_quality_stats', 'minute', fn (): CallQualityStat => CallQualityStat::factory()->create(['minute' => '2024-01-10 00:00:00+00'])],
    'the views of a video' => ['education.video_views', 'health_video_events', 'occurred_at', fn (): HealthVideoEvent => HealthVideoEvent::factory()->create(['occurred_at' => '2024-01-10 00:00:00+00'])],
]);
