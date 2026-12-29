<?php

declare(strict_types=1);

namespace App\Modules\Vault\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Vault\Actions\Uploads\EmptyUpload;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\FilesPointedAt;
use App\Modules\Vault\Support\MayDestroy;
use App\Modules\Vault\Support\UploadStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Hourly (plan-WP-18 decision 9): ends the uploads whose day is over, then deletes the files of every upload that ended without
 * a paper. An upload that must wait (a legal hold, a switched-off account) ends too and keeps its files; it is found again
 * because its pages are still there, and it never takes the place of one that may go.
 */
final class ExpireUploadSessionsJob implements ShouldQueue
{
    use Queueable;

    private const int FILES_A_RUN = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(Clock $clock, EmptyUpload $empty, FilesPointedAt $references): void
    {
        $now = $clock->now()->format('Y-m-d H:i:s.uP');
        // One statement: an upload that is being saved holds its row, and is confirmed when this one reads it again.
        DB::update("UPDATE upload_sessions SET status = 'expired', updated_at = ? WHERE status IN ('received', 'reduced') AND expires_at <= ?", [$now, $now]);

        // A reference nobody knows stops the run here; inside the loop it would pass for one broken upload.
        $references->compare();
        $deleted = 0;
        foreach ($this->toEmpty() as $upload) {
            if ($deleted >= self::FILES_A_RUN) {
                return;
            }
            try {
                $deleted += $empty->handle($upload->person_id, $upload->id);
            } catch (Throwable $failed) {
                report($failed);
            }
        }
    }

    /** @return iterable<UploadSession> each holds at least one file, so a run never needs more of them than files */
    private function toEmpty(): iterable
    {
        $ended = UploadSession::query()
            ->whereNull('upload_sessions.vault_item_id')
            ->whereIn('upload_sessions.status', [UploadStatus::Expired->value, UploadStatus::Abandoned->value, UploadStatus::Refused->value])
            ->where(fn ($files) => $files
                ->whereNotNull('upload_sessions.original_file_id')
                ->orWhereNotNull('upload_sessions.reduced_file_id')
                ->orWhereExists(fn ($pages) => $pages->from('vault_item_pages')->whereColumn('vault_item_pages.upload_session_id', 'upload_sessions.id')->whereNull('vault_item_pages.vault_item_id')));

        // In no order: asked for by id, the database would walk every upload ever saved to find these few.
        return MayDestroy::onlyFree($ended, 'upload_sessions.person_id')->limit(self::FILES_A_RUN)
            ->get(['upload_sessions.id', 'upload_sessions.person_id']);
    }
}
