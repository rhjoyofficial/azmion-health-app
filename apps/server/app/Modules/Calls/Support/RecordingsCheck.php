<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Health\HealthCheck;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Jobs\BringBackupInJob;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\RecordingTrack;
use RuntimeException;

/**
 * Red when a recording is in danger (plan-WP-16 decisions 25, 27 and 39): the disk has no room for it, the recorder does not begin, or a
 * piece has not come and may lie in clear somewhere. Asked of our own rows: the recorder stands in a network that we do not reach.
 */
final class RecordingsCheck implements HealthCheck
{
    /** A recorder begins in seconds; after this it does not work. */
    private const int BEGIN_MINUTES = 2;

    public function __construct(private readonly StorageRoom $room, private readonly PracticeLock $door, private readonly Clock $clock) {}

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
        $late = RecordingTrack::query()->whereNull('clear_deleted_at')->whereIn('status', [PieceStatus::Sealing->value, PieceStatus::Failed->value])
            ->where('created_at', '<', $now->subMinutes(BringBackupInJob::MINUTES))->where('ended_at', '<', $now->subMinutes(BringBackupInJob::MINUTES))->count();
        if ($late > 0) {
            throw new RuntimeException("{$late} pieces of recordings have not come for more than ".BringBackupInJob::MINUTES.' minutes: a clear file may lie on the machine of the recorder');
        }
    }
}
