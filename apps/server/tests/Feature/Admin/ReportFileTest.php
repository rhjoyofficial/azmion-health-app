<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Report;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Admin\Jobs\EndReportFilesJob;
use App\Modules\Admin\Jobs\MakeReportFileJob;
use App\Modules\Admin\Models\ReportExport;
use App\Modules\Admin\Reports\ReportRefused;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Support\AccessFixtures;
use Tests\Support\ReportFixtures as R;
use Tests\Support\RightsFixtures;
use Tests\Support\SupportFixtures;

/*
 * A report as a file (AD-55; plan-WP-24 decisions 7, 8 and 11): ordered with a right of its own, made at one moment, taken only by whoever
 * ordered it and still may, written down each time, and gone by itself. Runs against the real store, test buckets only.
 */

const WP24A_ORDER = ['report' => 'consults', 'from' => '2027-01-19', 'to' => '2027-01-19'];

beforeEach(function (): void {
    $this->withoutVite();
    config(['sheets.folder' => $this->sheets = storage_path('framework/cache/test-sheets-'.bin2hex(random_bytes(6)))]);
    $this->clock = AccessFixtures::boot('2027-01-20 06:00:00');
    $this->ops = AccessFixtures::staff(['OPS']);
});

afterEach(function (): void {
    RightsFixtures::cleanFiles();
    File::deleteDirectory($this->sheets);
});

/** @param  array<string, mixed>  $asked */
function wp24a_order(User $by, array $asked = [], string $format = 'csv'): TestResponse
{
    return SupportFixtures::post($by, '/admin/exports', [...WP24A_ORDER, 'format' => $format, ...$asked]);
}

function wp24a_export(): ReportExport
{
    return ReportExport::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
}

/** Follows the way of a browser: the button, then the signed address of the file. */
function wp24a_take(User $by, ReportExport $export): TestResponse
{
    $to = SupportFixtures::get($by, "/admin/exports/{$export->id}/file")->assertRedirect()->headers->get('Location');

    return SupportFixtures::get($by, (string) $to);
}

/** @return list<list<string>> */
function wp24a_lines(string $csv): array
{
    $lines = array_filter(explode("\n", substr($csv, 3)), static fn (string $line): bool => $line !== '');

    return array_values(array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, escape: '')), $lines));
}

it('makes the file, and it says what the page says', function (): void {
    R::done(3, '2027-01-19T05:00:00Z');
    wp24a_order($this->ops)->assertRedirect('/admin/exports')->assertSessionHasNoErrors();
    $export = wp24a_export();

    expect($export)->status->toBe('ready')->row_count->toBe(3)->format->toBe('csv')->requested_by->toBe($this->ops->id)
        ->and($export->as_of?->toIso8601ZuluString())->toBe('2027-01-20T06:00:00Z')
        ->and($export->expires_at?->equalTo($this->clock->now()->addDays(app(SettingsService::class)->int('retention.exports.days'))))->toBeTrue();

    $answer = wp24a_take($this->ops, $export)->assertOk();
    $lines = wp24a_lines($answer->streamedContent());
    $page = SupportFixtures::page($this->ops, '/admin/reports/consults?from=2027-01-19&to=2027-01-19');

    expect((string) $answer->headers->get('Content-Disposition'))->toContain('attachment')->toContain('consults-2027-01-19-2027-01-19.csv')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($lines)->toHaveCount(6)
        ->and($lines[0][0])->toBe('Consults, 2027-01-19 to 2027-01-19, as of 2027-01-20 12:00')
        ->and($lines[1])->toHaveCount(count($page['columns']))->toContain('Wait (seconds)')
        ->and(array_column(array_slice($lines, 2, 3), 1))->toBe(array_column($page['rows'], 'booking'))
        ->and($lines[5][0])->toBe('Sum')
        ->and($lines[5][array_search('done', array_column($page['columns'], 'key'), true)])->toBe((string) $page['sums']['done']);
});

it('writes who ordered it and each time it was taken, with no name in it', function (): void {
    wp24a_order($this->ops);
    $export = wp24a_export();
    wp24a_take($this->ops, $export);
    wp24a_take($this->ops, $export);

    expect(AccessFixtures::audits('report.ordered'))->toHaveCount(1)->and(AccessFixtures::audits('report.taken'))->toHaveCount(2)
        ->and($export->refresh()->download_count)->toBe(2)
        ->and(DB::table('audit_logs')->where('action', 'report.taken')->value('reason'))->toBe('consults 2027-01-19 2027-01-19 csv');
});

it('writes Excel with numbers as numbers', function (): void {
    R::done(1, '2027-01-19T05:00:00Z');
    wp24a_order($this->ops, format: 'xlsx');
    $path = tempnam(sys_get_temp_dir(), 'w24');
    file_put_contents($path, wp24a_take($this->ops, wp24a_export())->assertOk()->streamedContent());
    $reader = new Reader;
    $reader->open($path);
    $rows = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $rows[] = array_values($row->cells);
        }
    }
    $reader->close();
    unlink($path);

    expect(array_filter($rows[2], static fn (Cell $cell): bool => $cell instanceof Cell\NumericCell))->not->toBe([])
        ->and($rows[2][0])->toBeInstanceOf(Cell\StringCell::class);
});

it('gives the one that is being made when somebody orders the same twice', function (): void {
    Queue::fake();
    wp24a_order($this->ops);
    wp24a_order($this->ops);
    wp24a_order($this->ops, format: 'xlsx');
    wp24a_order($this->ops, ['only' => ['mode' => 'video']]);
    wp24a_order(AccessFixtures::staff(['OPS']));

    expect(ReportExport::query()->count())->toBe(4);
    Queue::assertPushedOn('report-files', MakeReportFileJob::class);
    Queue::assertPushedTimes(MakeReportFileJob::class, 4);
});

it('takes no order for a report, a form or days that are not theirs', function (array $asked, string $format, int|string $answer): void {
    $sent = wp24a_order($this->ops, $asked, $format);
    is_int($answer) ? $sent->assertStatus($answer) : $sent->assertSessionHasErrors($answer);

    expect(ReportExport::query()->count())->toBe(0);
})->with([
    [['report' => 'money'], 'csv', 404], [['report' => 'nothing'], 'csv', 404], [[], 'ods', 'format'], [['from' => '2027-01-20'], 'csv', 'from'],
    [['report' => ['consults']], 'csv', 'report'],
]);

it('needs a right of its own', function (): void {
    DB::table('role_permissions')->whereNotIn('role_id', DB::table('roles')->select('id')->where('code', 'ADM'))->whereIn('permission_id', DB::table('permissions')->select('id')->where('key', 'admin.reports.export'))->delete();
    Cache::flush();
    app()->forgetScopedInstances();

    wp24a_order($this->ops)->assertForbidden();
    SupportFixtures::get($this->ops, '/admin/exports')->assertForbidden();
    expect(SupportFixtures::page($this->ops, '/admin/reports/consults')['orderUrl'])->toBeNull();
});

it('opens a file to nobody but whoever ordered it', function (): void {
    wp24a_order($this->ops);
    $export = wp24a_export();
    $address = (string) SupportFixtures::get($this->ops, "/admin/exports/{$export->id}/file")->headers->get('Location');

    foreach ([AccessFixtures::staff(['OPS']), AccessFixtures::staff(['ADM'])] as $other) {
        SupportFixtures::get($other, "/admin/exports/{$export->id}/file")->assertNotFound();
        SupportFixtures::get($other, $address)->assertNotFound();
        expect(SupportFixtures::page($other, '/admin/exports')['files']['data'])->toBe([]);
    }
    expect($export->refresh()->download_count)->toBe(0)
        ->and(SupportFixtures::get($this->ops, (string) preg_replace('/signature=\w{4}/', 'signature=0000', $address))->status())->toBeIn([403, 404]);
});

it('gives nothing any more once the role is gone, neither made nor taken', function (): void {
    wp24a_order($this->ops);
    $ready = wp24a_export();
    Queue::fake();
    wp24a_order($this->ops, format: 'xlsx');
    $waiting = wp24a_export();
    DB::table('user_roles')->where('user_id', $this->ops->id)->delete();
    Cache::flush();
    app()->forgetScopedInstances();
    app()->call([new MakeReportFileJob($waiting->id), 'handle']);

    expect($waiting->refresh())->status->toBe('failed')->failed_reason->toBe(ReportRefused::RIGHT_GONE)->file_id->toBeNull()
        ->and(SupportFixtures::get($this->ops, "/admin/exports/{$ready->id}/file")->status())->toBeIn([403, 404]);
});

it('makes no file that is too long, and says so', function (): void {
    R::done(3, '2027-01-19T05:00:00Z');
    // The setting itself knows no fewer than a thousand.
    DB::table('setting_definitions')->where('key', 'reports.max_rows')->update(['min_value' => 1]);
    app(SettingsService::class)->asSystem()->set('reports.max_rows', 2, SettingScope::global(), 'Test');
    wp24a_order($this->ops);

    expect(wp24a_export())->status->toBe('failed')->failed_reason->toBe(ReportRefused::TOO_MANY_ROWS)
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(SupportFixtures::page($this->ops, '/admin/exports')['files']['data'][0])->toMatchArray(['state' => 'failed', 'failedReason' => 'too_many_rows', 'url' => null]);
});

it('makes no file whose rows and sums differ, and tells us', function (): void {
    Exceptions::fake();
    app()->bind('wp24a.wrong', static fn (): Report => new class implements Report
    {
        public function key(): string
        {
            return 'wrong';
        }

        public function sight(User $user): Sight
        {
            return Sight::Rows;
        }

        public function narrows(Sight $sight): array
        {
            return [];
        }

        public function columns(Sight $sight): array
        {
            return [new Column('day', Unit::Day), new Column('paid', Unit::Taka, adds: true)];
        }

        public function rows(Ask $ask): iterable
        {
            yield ['day' => '2027-01-19', 'paid' => 100];
        }

        public function sums(Ask $ask): array
        {
            return ['paid' => 101];
        }
    });
    app()->tag('wp24a.wrong', Report::TAG);
    wp24a_order($this->ops, ['report' => 'wrong']);

    expect(wp24a_export())->status->toBe('failed')->failed_reason->toBe(ReportRefused::SUMS_DIFFER);
    Exceptions::assertReported(static fn (ReportRefused $e): bool => $e->getMessage() === 'sums_differ: paid');
});

it('works on an order once, and again when its worker died', function (): void {
    Queue::fake();
    wp24a_order($this->ops);
    $export = wp24a_export();
    ReportExport::query()->whereKey($export->id)->update(['status' => 'running', 'updated_at' => $this->clock->now()]);
    app()->call([new MakeReportFileJob($export->id), 'handle']);
    expect($export->refresh()->status)->toBe('running');

    $this->clock->set('2027-01-20 06:06:00');
    app()->call([new MakeReportFileJob($export->id), 'handle']);
    expect($export->refresh()->status)->toBe('ready');
});

it('ends by itself: the file goes, the line stays, and the deletion is written down', function (): void {
    wp24a_order($this->ops);
    $export = wp24a_export();
    $address = (string) SupportFixtures::get($this->ops, "/admin/exports/{$export->id}/file")->headers->get('Location');
    $days = app(SettingsService::class)->int('retention.exports.days');
    $this->clock->set($this->clock->now()->addDays($days)->format('Y-m-d H:i:s'));
    // Over already, before the hour has come round.
    SupportFixtures::get($this->ops, "/admin/exports/{$export->id}/file")->assertNotFound();
    expect(SupportFixtures::get($this->ops, $address)->status())->toBeIn([403, 404]);

    app()->call([new EndReportFilesJob, 'handle']);
    app()->call([new EndReportFilesJob, 'handle']);

    expect($export->refresh()->status)->toBe('expired')
        ->and(StoredFile::query()->findOrFail($export->file_id)->isDeleted())->toBeTrue()
        ->and(DB::table('deletion_logs')->where('data_type', 'export_jobs')->where('record_id', $export->id)->count())->toBe(1);
});

it('says of an order nobody works on that it was stopped, so it can be ordered again', function (): void {
    Queue::fake();
    wp24a_order($this->ops);
    $this->clock->set('2027-01-20 08:00:01');
    app()->call([new EndReportFilesJob, 'handle']);

    expect(wp24a_export())->status->toBe('failed')->failed_reason->toBe(ReportRefused::STOPPED);
    wp24a_order($this->ops);
    expect(ReportExport::query()->count())->toBe(2);
});

it('takes away every hour what a killed worker left of a file, and keeps no part of a file that was made', function (): void {
    wp24a_order($this->ops, format: 'xlsx');
    expect(File::directories($this->sheets))->toBe([]);

    $left = "{$this->sheets}/report-".strtolower((string) Str::uuid7($this->clock->now()->subHours(2)));
    File::ensureDirectoryExists($left);
    app()->call([new EndReportFilesJob, 'handle']);
    expect(is_dir($left))->toBeFalse();
});

it('leaves the copies patients asked for alone', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(static fn ($event): bool => str_contains((string) $event->description, 'EndReportFilesJob'));

    expect($events)->toHaveCount(1)->and(ReportExport::query()->toSql())->toContain('"kind"')
        ->and(ReportExport::query()->create(['requested_by' => $this->ops->id, 'params' => [], 'params_hash' => hash('sha256', 'x', true), 'format' => 'csv', 'status' => 'queued', 'created_at' => now()])->refresh()->kind)->toBe('admin_report');
});
