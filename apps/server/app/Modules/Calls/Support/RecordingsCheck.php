<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Files\Intake;
use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\RecordingReplay;
use App\Modules\Calls\Models\RecordingTrack;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Red when a recording is in danger (plan-WP-16 decisions 25, 27 and 39): the disk has no room for it, the recorder does not begin, or a
 * piece has not come and may lie in clear somewhere. Asked of our own rows: the recorder stands in a network that we do not reach.
 */
final class RecordingsCheck implements HealthCheck
{
    /** A recorder begins in seconds; after this it does not work. */
    private const int BEGIN_MINUTES = 2;

    /** A copy waits so long for its turn; between two films the joiner is away for seconds only. */
    private const int COPY_MINUTES = 10;

    public function __construct(private readonly StorageRoom $room, private readonly JoinRoom $joiner, private readonly PracticeLock $door, private readonly Intake $intake, private readonly Clock $clock) {}

    public function name(): string
    {
        return 'recordings';
    }

    public function run(): void
    {
        if (! config()->boolean('services.livekit.recorder') || ! $this->door->isOpen()) {
            return;
        }
        $now = $this->clock->now();
        if (! $this->room->isEnough()) {
            throw new RuntimeException('there is no room for recordings on the disk of the file store, or nobody can say how much there is');
        }
        if (RecordingTrack::query()->where('status', PieceStatus::Asked->value)->where('created_at', '<', $now->subMinutes(self::BEGIN_MINUTES))
            ->whereIn('call_session_id', CallSession::query()->whereNull('ended_at')->select('id'))->exists()) {
            throw new RuntimeException('the recorder does not begin to record an open call');
        }
        $turn = $now->subMinutes(self::COPY_MINUTES);
        if (RecordingReplay::query()->where('status', 'queued')->where('updated_at', '<', $turn)->exists()
            && ! RecordingReplay::query()->where('status', 'composing')->where('updated_at', '>=', $turn)->exists() && ! $this->joiner->isIdle()) {
            throw new RuntimeException('a copy of a recording waits and the film joiner gives no sign');
        }
        $since = $now->subMinutes(BringBackupInJob::MINUTES);
        // Counted from the end of its room too: when the queue stands still, nobody has written down that the piece ended.
        $late = RecordingTrack::query()->whereNull('clear_deleted_at')->whereIn('status', [...PieceStatus::unfinished(), PieceStatus::Failed->value, PieceStatus::Complete->value])
            ->where('created_at', '<', $since)->where(static fn (Builder $end) => $end->where('ended_at', '<', $since)
            ->orWhere(static fn (Builder $room) => $room->whereNotNull('started_at')->whereNull('ended_at')->whereIn('call_session_id', CallSession::query()->where('ended_at', '<', $since)->select('id'))))
            ->count();
        if ($late > 0) {
            throw new RuntimeException("{$late} pieces of recordings have not come, or still lie in clear, for more than ".BringBackupInJob::MINUTES.' minutes: a clear file may lie on the machine of the recorder too');
        }
        foreach ($this->intake->keys(PieceName::FOLDER) as $writtenAt) {
            if ($writtenAt->lessThan($since)) {
                throw new RuntimeException('a piece of a recording lies in clear in the file store for more than '.BringBackupInJob::MINUTES.' minutes');
            }
        }
    }
}
