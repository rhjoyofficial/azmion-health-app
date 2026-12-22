<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\ExportJobs;
use App\Modules\Accounts\Support\LegalHolds;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Hourly tidy-up of "my data" exports (plan-WP-08 decision 30).
 *
 * 1. A `ready` export past `expires_at` becomes `expired`. The download reads the hour itself, so this only tidies up:
 *    late, twice or never, nobody gets a file past its hour.
 * 2. The file of an export older than `retention.exports.days` is deleted through FileStore, with one `deletion_logs`
 *    row, except while a legal hold is live for the export's person (decision 34): then the file is kept, and the run
 *    says how many it kept.
 * 3. The same for a file in the exports bucket that no export names (a worker was stopped before it could, or the store
 *    refused to delete it then), with the file itself as the record in `deletion_logs`.
 *
 * Idempotent: a file that is already deleted is not found again, so a second run writes nothing.
 */
final class PruneExportsJob implements ShouldQueue
{
    use Queueable;

    public const string RULE = 'retention.exports.days';

    private const int AT_ONCE = 200;

    /** What the last handle() of this object did (the same numbers go to the log). */
    public int $expired = 0;

    public int $deleted = 0;

    public int $kept = 0;

    public function handle(Clock $clock, SettingsService $settings, ExportJobs $exports, FileStore $files, LegalHolds $holds): void
    {
        $now = $clock->now();
        $this->expired = $exports->expireReady($now);

        $days = $settings->int('retention.exports.days');
        $runId = strtolower((string) Str::uuid7($now));
        $this->deleted = 0;
        $this->kept = 0;
        $after = null;
        do {
            $batch = $exports->withFileOlderThan($now->subDays($days), self::AT_ONCE, $after);
            foreach ($batch as $job) {
                $after = $job->id;
                match ($this->removeFile($job->file_id, $job->person_id, 'export_jobs', $job->id, $files, $holds, $now, $days, $runId, fn () => $exports->closeForRetention($job->id))) {
                    'deleted' => $this->deleted++,
                    'kept' => $this->kept++,
                    default => null,
                };
            }
        } while (count($batch) === self::AT_ONCE);

        $after = null;
        do {
            $batch = $exports->unnamedOlderThan($now->subDays($days), self::AT_ONCE, $after);
            foreach ($batch as $file) {
                $after = $file->id;
                match ($this->removeFile($file->id, $file->owner_person_id, 'files', $file->id, $files, $holds, $now, $days, $runId)) {
                    'deleted' => $this->deleted++,
                    'kept' => $this->kept++,
                    default => null,
                };
            }
        } while (count($batch) === self::AT_ONCE);

        Log::info('exports pruned', ['run' => $runId, 'expired' => $this->expired, 'files_deleted' => $this->deleted, 'kept_for_legal_hold' => $this->kept]);
    }

    /**
     * One file, in one transaction. The hold is asked under the person row lock, which placing a hold also takes, so a
     * hold that is being placed right now is either seen here or waits until this file is gone.
     *
     * @param  'export_jobs'|'files'  $table  the table of the record the log names
     * @param  (Closure(): void)|null  $before  what is written with it, before the file goes
     * @return 'deleted'|'kept'|'gone'
     */
    private function removeFile(?string $fileId, ?string $personId, string $table, string $recordId, FileStore $files, LegalHolds $holds, CarbonImmutable $now, int $days, string $runId, ?Closure $before = null): string
    {
        return DB::transaction(function () use ($fileId, $personId, $table, $recordId, $files, $holds, $now, $days, $runId, $before): string {
            if ($personId !== null) {
                DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$personId]);
                if ($holds->blocks($personId)) {
                    return 'kept';
                }
            }
            $file = StoredFile::query()->whereKey($fileId)->lockForUpdate()->first();
            if ($file === null || $file->isDeleted()) {
                return 'gone';
            }
            $before?->__invoke();
            $files->delete($file, self::RULE);
            DB::insert(
                'INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$table, $recordId, $personId, 'deleted', 'retention', self::RULE, (string) $days, 1, $runId, $now->format('Y-m-d H:i:s.uP')],
            );

            return 'deleted';
        }, 2);
    }
}
