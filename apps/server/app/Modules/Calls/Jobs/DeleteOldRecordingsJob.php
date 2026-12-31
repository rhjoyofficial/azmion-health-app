<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Calls\Actions\Recording\DeleteOldRecording;
use App\Modules\Calls\Actions\Recording\DropPieces;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Every night (plan-WP-16 decision 29): recordings whose time is over, and pictures, whose time may be over earlier than that of the sound. */
final class DeleteOldRecordingsJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 500;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Recordings);
    }

    public function handle(DeleteOldRecording $delete, DropPieces $drop, Clock $clock): void
    {
        $this->finish($drop);
        $now = $clock->now();
        // Held ones come up every night; the walk by id takes in all that are due, however many are held.
        foreach (['retention_until', 'video_retention_until'] as $column) {
            $last = null;
            $done = 0;
            do {
                $ids = Recording::query()->whereNull('deleted_at')->where($column, '<=', $now)->when($last !== null, fn ($query) => $query->where('id', '>', $last))->orderBy('id')->limit(100)->pluck('id');
                foreach ($ids as $id) {
                    try {
                        $done += $delete->handle((string) $id) ? 1 : 0;
                    } catch (Throwable $trouble) {
                        // One file that cannot be deleted keeps nobody else's.
                        report($trouble);
                    }
                }
                $last = $ids->last();
            } while ($ids->count() === 100 && $done < self::AT_ONCE);
        }
    }

    /** What a run that was killed between the row and its files left behind: pieces of a deleted recording, pictures of one that keeps the sound. */
    private function finish(DropPieces $drop): void
    {
        RecordingTrack::query()->where('status', '<>', PieceStatus::Deleted->value)
            ->where(fn ($query) => $query->whereIn('recording_id', Recording::query()->whereNotNull('deleted_at')->select('id'))
                ->orWhere(fn ($query) => $query->where('kind', 'video')->whereIn('recording_id', Recording::query()->where('mode', 'audio_only')->select('id'))))
            ->orderBy('id')->limit(self::AT_ONCE)->get(['id', 'recording_id', 'kind'])
            ->each(static fn (RecordingTrack $one) => $drop->handle($one->recording_id, 'the time it is kept is over', $one->kind === 'video' ? 'video' : 'audio'));
    }
}
