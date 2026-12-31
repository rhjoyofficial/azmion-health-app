<?php

declare(strict_types=1);

use App\Modules\Foundation\Models\ExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IndexPlan;

/*
 * What the database itself holds about a report as a file, and the indexes the reports read (plan-WP-24 "Database first", migrations
 * 024005 and 024010). Each rule refuses one bad row and lets one good row through.
 */

const WP24A_MIGRATIONS = ['migrations/2026_12_31_024005_report_indexes.php', 'migrations/2026_12_31_024010_extend_export_jobs.php'];

/** @param array<string, mixed> $values */
function wp24a_report(array $values = []): ExportJob
{
    return ExportJob::factory()->report()->create($values);
}

describe('a report as a file', function (): void {
    it('names no person, and says its shape and what was asked for', function (array $values, string $constraint): void {
        schemaRefuses(fn () => wp24a_report($values), $constraint);
    })->with([
        'a person' => [fn (): array => ['person_id' => ExportJob::factory()->create()->person_id], 'export_jobs_report_check'],
        'no shape' => [['format' => null], 'export_jobs_report_check'],
        'no hash' => [['params_hash' => null], 'export_jobs_report_check'],
        'a shape nobody writes' => [['format' => 'pdf'], 'export_jobs_format_check'],
        'a hash that is none' => [['params_hash' => 'consults'], 'export_jobs_params_hash_check'],
    ]);

    it('leaves the copy of the own data as it was', function (): void {
        schemaAccepts(fn () => ExportJob::factory()->create());
        schemaAccepts(fn () => wp24a_report(['format' => 'xlsx']));
    });

    it('says why it failed, and only then', function (): void {
        schemaRefuses(fn () => wp24a_report(['status' => 'ready', 'failed_reason' => 'sums_differ']), 'export_jobs_failed_reason_check');
        schemaRefuses(fn () => wp24a_report(['status' => 'failed', 'failed_reason' => 'The sum of Mr. Karim is wrong']), 'export_jobs_failed_reason_check');
        schemaAccepts(fn () => wp24a_report(['status' => 'failed', 'failed_reason' => 'sums_differ']));
    });

    it('is being made once for one person and one question', function (string $first, string $second): void {
        $job = wp24a_report(['status' => $first]);
        $same = ['requested_by' => $job->requested_by, 'params_hash' => $job->params_hash];

        schemaRefuses(fn () => wp24a_report([...$same, 'status' => $second]), 'export_jobs_one_report_unique');
        schemaAccepts(fn () => wp24a_report(['params_hash' => $job->params_hash]));
        schemaAccepts(fn () => wp24a_report(['requested_by' => $job->requested_by]));
        DB::table('export_jobs')->where('id', $job->id)->update(['status' => 'ready']);
        schemaAccepts(fn () => wp24a_report([...$same, 'status' => $second]));
    })->with([['queued', 'queued'], ['queued', 'running'], ['running', 'queued']]);

    it('keeps who asked and what was asked', function (array $change): void {
        $job = wp24a_report();

        schemaRefuses(fn () => DB::table('export_jobs')->where('id', $job->id)->update($change), 'a report keeps who asked and what was asked');
        schemaAccepts(fn () => DB::table('export_jobs')->where('id', $job->id)->update(['status' => 'running', 'as_of' => CarbonImmutable::now()]));
    })->with([
        'who' => [fn (): array => ['requested_by' => ExportJob::factory()->create()->requested_by]],
        'what' => [['params' => '{"report":"money"}']],
        'the hash' => [['params_hash' => str_repeat('b', 64)]],
        'the shape' => [['format' => 'xlsx']],
        'the kind' => [['kind' => 'fhir_bundle']],
    ]);
});

it('reads a time of a report from an index', function (string $sql, array $serve): void {
    $plan = IndexPlan::of($sql, ['2027-01-01 00:00:00+00', '2027-02-01 00:00:00+00']);

    expect(array_filter($serve, static fn (string $index): bool => str_contains($plan, $index)))->not->toBe([], $plan);
})->with([
    'consults by their end' => ['SELECT count(*) FROM consults WHERE ended_at >= ? AND ended_at < ?', ['consults_ended_index']],
    'complaints by the day they came' => ['SELECT count(*) FROM complaints WHERE created_at >= ? AND created_at < ?', ['complaints_created_at_index']],
    'cancelled bookings' => ['SELECT count(*) FROM bookings WHERE cancelled_at >= ? AND cancelled_at < ?', ['bookings_cancelled_at_index']],
    'refunds' => ['SELECT count(*) FROM refunds WHERE created_at >= ? AND created_at < ?', ['refunds_created_at_index']],
]);

it('goes back and comes again', function (): void {
    foreach (array_reverse(WP24A_MIGRATIONS) as $file) {
        (require database_path($file))->down();
    }
    expect(Schema::hasColumns('export_jobs', ['format']))->toBeFalse()->and(Schema::hasIndex('refunds', 'refunds_created_at_index'))->toBeFalse();

    foreach (WP24A_MIGRATIONS as $file) {
        (require database_path($file))->up();
    }
    expect(Schema::hasColumns('export_jobs', ['format', 'as_of', 'failed_reason', 'params_hash']))->toBeTrue()
        ->and(Schema::hasIndex('refunds', 'refunds_created_at_index'))->toBeTrue();
});
