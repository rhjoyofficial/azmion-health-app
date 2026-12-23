<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use App\Modules\Accounts\Models\DataRightsRequest;
use App\Modules\Accounts\Support\Erasure\ErasureLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes the files an erasure handed over (plan-WP-08 decision 33), at most 100 a job, and writes one log row each with
 * the run they belong to. EraseAccount and EraseDependant queue it after their commit. A file that is already deleted is
 * skipped, so a second try only does what is left; one the storage refuses holds up no other, and the job is tried again.
 */
final class DeleteErasedFilesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> seconds before the next try: a storage that is down needs a while */
    public array $backoff = [60, 900];

    /**
     * @param  list<string>  $fileIds
     * @param  string  $requestId  the deletion request (`rule_value` of the log rows)
     * @param  string  $jobRunId  the run of EraseAccount or EraseDependant the rows belong to
     */
    public function __construct(public readonly array $fileIds, public readonly string $requestId, public readonly string $jobRunId)
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(FileStore $files): void
    {
        $personId = (string) DataRightsRequest::query()->whereKey($this->requestId)->where('type', 'deletion')->where('status', 'done')->firstOrFail()->person_id;
        $failed = null;
        foreach ($this->fileIds as $fileId) {
            try {
                DB::transaction(fn () => $this->delete($files, $fileId, $personId), 2);
            } catch (Throwable $why) {
                $failed = $why;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    private function delete(FileStore $files, string $fileId, string $personId): void
    {
        $file = StoredFile::query()->whereKey($fileId)->lockForUpdate()->first();
        if ($file === null || $file->isDeleted()) {
            return;
        }
        DB::insert('INSERT INTO deletion_logs (data_type, record_id, person_id, method, trigger, rule_key, rule_value, files_deleted, job_run_id, deleted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, now())', ['files', $file->id, $personId, 'deleted', ErasureLog::TRIGGER, ErasureLog::RULE, $this->requestId, $this->jobRunId]);
        // The object last: when the storage refuses, the row and its log line roll back and the file is found again.
        $files->delete($file, ErasureLog::RULE);
    }
}
