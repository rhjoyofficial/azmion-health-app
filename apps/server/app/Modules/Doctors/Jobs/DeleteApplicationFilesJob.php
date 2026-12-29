<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Core\DataRights\ErasureRun;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Doctors\Support\ApplicationFiles;
use App\Modules\Doctors\Support\DoctorErasureLog;
use App\Modules\Doctors\Support\OperationsNotices;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes the files of an erased application, or of a doctor who left (plan-WP-11 decisions 19 and 58), at most 100 a job, each in a transaction of its own
 * with its log row. A file that is gone already is skipped, so a second try does only what is left; one the storage refuses
 * holds up no other. After the last try operations and the admins are told, and the night job queues what is left again:
 * it finds the files in the folder of the doctor, so a job that was lost loses nothing.
 */
final class DeleteApplicationFilesJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 100;

    public int $tries = 3;

    /** @var list<int> seconds before the next try: a storage that is down needs a while */
    public array $backoff = [60, 900];

    /** @param  list<string>  $fileIds */
    public function __construct(public readonly string $doctorId, public readonly array $fileIds)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    /**
     * After the commit. A queue that is away does not undo the erasure: it is reported, and the next night finds the files.
     *
     * @param  list<string>  $fileIds
     */
    public static function queueFor(string $doctorId, array $fileIds): void
    {
        DB::afterCommit(function () use ($doctorId, $fileIds): void {
            foreach (array_chunk($fileIds, self::AT_ONCE) as $some) {
                try {
                    self::dispatch($doctorId, $some);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }

    public function handle(FileStore $files, Clock $clock): void
    {
        $run = $this->erasure();
        if ($run === null) {
            return;
        }
        $failed = null;
        foreach ($this->fileIds as $fileId) {
            try {
                DB::transaction(fn () => $this->delete($files, new DoctorErasureLog($run, $clock->now()), $fileId, $run->ruleKey), 2);
            } catch (Throwable $e) {
                $failed = $e;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    public function failed(?Throwable $why): void
    {
        OperationsNotices::filesLeft();
    }

    /** The run that erased this application or this doctor's working data, from its own log row; null when nothing did. */
    private function erasure(): ?ErasureRun
    {
        $row = DB::table('deletion_logs')->where('data_type', 'doctors')->where('record_id', $this->doctorId)->orderByDesc('deleted_at')->first();

        return $row === null ? null : new ErasureRun((string) $row->trigger, (string) $row->rule_key, (string) $row->rule_value, (string) $row->job_run_id);
    }

    private function delete(FileStore $files, DoctorErasureLog $log, string $fileId, string $rule): void
    {
        $file = StoredFile::query()->whereKey($fileId)->lockForUpdate()->first();
        if ($file === null || $file->isDeleted() || ApplicationFiles::isInUse($fileId)) {
            return;
        }
        $log->write('files', [$file->id], 'deleted', files: 1);
        // The object last: when the storage refuses, the row and its log line roll back and the file is found again.
        $files->delete($file, $rule);
    }
}
