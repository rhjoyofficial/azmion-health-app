<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Sheets\SheetFolder;
use App\Core\Time\Clock;
use App\Modules\Admin\Models\ReportExport;
use App\Modules\Admin\Reports\ReportRefused;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every hour: the file of a report whose days are over goes, with a line in `deletion_logs`; and an order nobody works on any more says so,
 * or the same report could never be ordered again (plan-WP-24 decision 11). And what a killed
 * worker left of a table goes (SheetFolder). Accounts does the same for the copies of the own data.
 */
final class EndReportFilesJob implements ShouldQueue
{
    use Queueable;

    private const string RULE = 'retention.exports.days';

    private const int WAITS_HOURS = 2;

    private const int AT_ONCE = 200;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::ReportFiles);
    }

    public function handle(FileStore $files, SettingsService $settings, Clock $clock, SheetFolder $folders): void
    {
        $folders->sweep();
        $now = $clock->now();
        ReportExport::query()->whereIn('status', ReportExport::WAITING)->where('updated_at', '<', $now->subHours(self::WAITS_HOURS))
            ->update(['status' => 'failed', 'failed_reason' => ReportRefused::STOPPED, 'updated_at' => $now]);

        $runId = strtolower((string) Str::uuid7($now));
        $over = ReportExport::query()->where('status', 'ready')->where('expires_at', '<=', $now)->orderBy('expires_at')->orderBy('id')->limit(self::AT_ONCE)->get();
        foreach ($over as $export) {
            DB::transaction(fn () => $this->end($export, $files, $settings->int(self::RULE), $runId, $now));
        }
    }

    private function end(ReportExport $export, FileStore $files, int $days, string $runId, CarbonImmutable $now): void
    {
        if (ReportExport::query()->whereKey($export->id)->where('status', 'ready')->update(['status' => 'expired', 'updated_at' => $now]) === 0) {
            return;
        }
        $file = StoredFile::query()->whereKey($export->file_id)->lockForUpdate()->first();
        if ($file === null || $file->isDeleted()) {
            return;
        }
        $files->delete($file, self::RULE);
        DB::insert('INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at) VALUES (?, ?, NULL, ?, ?, ?, ?, 1, ?, ?)',
            ['export_jobs', $export->id, 'deleted', 'retention', self::RULE, (string) $days, $runId, $now->format('Y-m-d H:i:s.uP')]);
    }
}
