<?php

declare(strict_types=1);

namespace App\Modules\Education\Jobs;

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Queues\QueueName;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Deletes files no video names any more (Support\VideoFiles::deleteAfterCommit): pieces of an upload, another film, an old cover.
 *
 * Nothing else finds them again, because the row that named them is changed or gone. So a store that is away must not end this: one
 * file that fails holds up no other, and the next try does only what is left. After the last try the job stays in the list of the
 * failed ones with the ids, and can be sent again from there.
 */
final class DeleteVideoFilesJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> seconds before the next try: about a day in all */
    public array $backoff = [60, 900, 7200, 86400];

    public int $timeout = 600;

    /**
     * @param  list<string>  $fileIds
     * @param  string  $reason  one word for the audit row of each file
     */
    public function __construct(public readonly array $fileIds, public readonly string $reason)
    {
        $this->onQueue(QueueName::Media);
    }

    public function handle(FileStore $files): void
    {
        $failed = null;
        foreach (StoredFile::query()->whereIn('id', $this->fileIds)->whereNull('deleted_at')->orderBy('id')->get() as $file) {
            try {
                $files->delete($file, $this->reason);
            } catch (Throwable $why) {
                $failed = $why;
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }
}
