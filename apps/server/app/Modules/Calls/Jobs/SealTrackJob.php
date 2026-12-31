<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Queues\QueueName;
use App\Modules\Calls\Actions\Recording\SealPiece;
use App\Modules\Calls\Actions\Recording\SettleRecording;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Seals one finished piece (SealPiece). Not tried again by itself: BringPiecesInJob comes every minute for whatever is left. */
final class SealTrackJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public readonly string $pieceId)
    {
        $this->onQueue(QueueName::Recordings);
    }

    /** @return list<object> only to save work; two at once would do no harm */
    public function middleware(): array
    {
        return [new WithoutOverlapping($this->pieceId)->dontRelease()->expireAfter($this->timeout)];
    }

    /** Whoever deletes the clear file of a piece takes this lock first, so it never goes while a job reads it. */
    public static function lockOf(string $pieceId): string
    {
        return new WithoutOverlapping($pieceId)->getLockKey(new self($pieceId));
    }

    public function handle(SealPiece $seal, SettleRecording $settle): void
    {
        if ($seal->handle($this->pieceId)) {
            $recordingId = RecordingTrack::query()->whereKey($this->pieceId)->value('recording_id');
            $consultId = Recording::query()->whereKey($recordingId)->value('consult_id');
            if (is_string($consultId)) {
                $settle->handle($consultId);
            }
        }
    }
}
