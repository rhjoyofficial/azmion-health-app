<?php

declare(strict_types=1);

namespace App\Modules\Admin\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Queues\QueueName;
use App\Core\Settings\SettingsService;
use App\Core\Sheets\SheetWriter;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\ReportExport;
use App\Modules\Admin\Reports\ReportFile;
use App\Modules\Admin\Reports\ReportRefused;
use App\Modules\Admin\Reports\ReportRights;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Makes the file of one report (plan-WP-24 decision 11), on workers of its own. It reads at one moment and holds no lock, so nothing that is
 * paid or booked meanwhile waits for it. Safe to run twice: only an export that waits is made, or one whose worker died.
 */
final class MakeReportFileJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [30];

    public function __construct(public readonly string $exportId)
    {
        $this->onQueue(QueueName::ReportFiles);
    }

    public function handle(ReportRights $rights, ReportFile $file, FileStore $files, SettingsService $settings, Clock $clock): void
    {
        $now = $clock->now();
        $isMine = ReportExport::query()->whereKey($this->exportId)->where(fn (Builder $one): Builder => $one->where('status', 'queued')
            ->orWhere(fn (Builder $one): Builder => $one->where('status', 'running')->where('updated_at', '<', $now->subSeconds($this->timeout))))->update(['status' => 'running', 'updated_at' => $now]) === 1;
        $export = $isMine ? ReportExport::query()->find($this->exportId) : null;
        if ($export === null) {
            return;
        }

        $before = app()->getLocale();
        $folder = storage_path("framework/cache/report-{$export->id}");
        try {
            app()->setLocale((string) $export->params['locale']);
            File::ensureDirectoryExists($folder, 0700);
            $this->make($export, $folder, $rights, $file, $files, $settings, $clock);
        } catch (ReportRefused $refused) {
            // A sum that does not add up is a mistake of ours: somebody must look. The others are said to whoever asked.
            $refused->reason === ReportRefused::SUMS_DIFFER && report($refused);
            self::end($export, $refused->reason, $clock);
        } catch (Throwable $e) {
            // The next try may take it at once.
            ReportExport::query()->whereKey($export->id)->where('status', 'running')->update(['status' => 'queued', 'updated_at' => $clock->now()]);
            throw $e;
        } finally {
            app()->setLocale($before);
            File::deleteDirectory($folder);
        }
    }

    public function failed(?Throwable $e): void
    {
        $export = ReportExport::query()->find($this->exportId);
        if ($export !== null) {
            self::end($export, ReportRefused::UNEXPECTED, app(Clock::class));
        }
    }

    /** @throws ReportRefused */
    private function make(ReportExport $export, string $folder, ReportRights $rights, ReportFile $file, FileStore $files, SettingsService $settings, Clock $clock): void
    {
        $user = User::query()->find($export->requested_by);
        [$report, $ask] = ($user === null ? null : $rights->still($user, $export)) ?? throw new ReportRefused(ReportRefused::RIGHT_GONE);

        $made = $file->write($report, $ask, $export->format, $path = "{$folder}/report", $folder);
        $stream = fopen($path, 'rb') ?: throw new RuntimeException('the file of the report cannot be read');
        try {
            $stored = $files->storeGenerated(ObjectPath::export($export->id), $stream, SheetWriter::MIME[$export->format],
                "{$report->key()}-{$ask->span->from}-{$ask->span->to}.{$export->format}", createdBy: $export->requested_by);
        } finally {
            is_resource($stream) && fclose($stream);
        }
        ReportExport::query()->whereKey($export->id)->where('status', 'running')->update([
            'status' => 'ready', 'file_id' => $stored->id, 'row_count' => $made['rows'], 'as_of' => $made['asOf'],
            'expires_at' => $clock->now()->addDays($settings->int('retention.exports.days')), 'updated_at' => $clock->now(),
        ]);
    }

    private static function end(ReportExport $export, string $reason, Clock $clock): void
    {
        ReportExport::query()->whereKey($export->id)->whereIn('status', ReportExport::WAITING)->update(['status' => 'failed', 'failed_reason' => $reason, 'updated_at' => $clock->now()]);
    }
}
