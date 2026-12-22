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
                match ($this->remove($job, $exports, $files, $holds, $now, $days, $runId)) {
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
     * @param  object{id: string, person_id: ?string, file_id: ?string}  $job
     * @return 'deleted'|'kept'|'gone'
     */
    private function remove(object $job, ExportJobs $exports, FileStore $files, LegalHolds $holds, CarbonImmutable $now, int $days, string $runId): string
    {
        return DB::transaction(function () use ($job, $exports, $files, $holds, $now, $days, $runId): string {
            if ($job->person_id !== null) {
                DB::update('UPDATE persons SET updated_at = updated_at WHERE id = ?', [$job->person_id]);
                if ($holds->blocks($job->person_id)) {
                    return 'kept';
                }
            }
            $file = StoredFile::query()->whereKey($job->file_id)->lockForUpdate()->first();
            if ($file === null || $file->isDeleted()) {
                return 'gone';
            }
            $exports->closeForRetention($job->id);
            $files->delete($file, self::RULE);
            DB::insert(
                'INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                ['export_jobs', $job->id, $job->person_id, 'deleted', 'retention', self::RULE, (string) $days, 1, $runId, $now->format('Y-m-d H:i:s.uP')],
            );

            return 'deleted';
        }, 2);
    }
}
