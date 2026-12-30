<?php

declare(strict_types=1);

namespace App\Modules\Calls\Jobs;

use App\Core\Files\Intake;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Calls\Actions\Recording\DropPieces;
use App\Modules\Calls\Actions\Recording\FollowPieces;
use App\Modules\Calls\Actions\Recording\SettleRecording;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\PieceName;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Every minute (plan-WP-16 decision 27): whatever a notice, a job or the recorder has left lying. A piece whose room is shut finds its
 * end, a file that came late through the backup folder is sealed, one that never came is given up after 15 minutes, and a clear file
 * nobody waits for, or that is refused for a week, is deleted. That nothing lies in clear is written down only after a look.
 */
final class BringBackupInJob implements ShouldQueue
{
    use Queueable;

    /** After this a file has not come (decision 27), and a clear one that still lies there is red on the health page. */
    public const int MINUTES = 15;

    /** So long a file may still come for a piece that was given up: the backup of a recorder that was off for a day. */
    private const int LATE_DAYS = 7;

    /** A clear file is refused so often, and since so long, before it may go. */
    private const int REFUSALS = 2;

    private const int REFUSED_HOURS = 24;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue(QueueName::Recordings);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new WithoutOverlapping('bring-backup-in')->dontRelease()->expireAfter($this->timeout)];
    }

    public function handle(FollowPieces $follow, SettleRecording $settle, Intake $intake, DropPieces $drop, Clock $clock): void
    {
        CallSession::query()->whereNotNull('ended_at')->whereIn('id', RecordingTrack::query()->select('call_session_id')->whereNull('clear_deleted_at')->whereIn('status', PieceStatus::unfinished()))
            ->orderBy('id')->each($follow->handle(...));
        // Rooms that still run have pieces to seal too: the change of every five minutes.
        CallSession::query()->whereNull('ended_at')->whereIn('id', RecordingTrack::query()->select('call_session_id')->whereNull('clear_deleted_at')->where('status', PieceStatus::Sealing->value))
            ->orderBy('id')->pluck('id')->each($follow->seal(...));
        $this->giveUp($clock);
        Recording::query()->whereIn('status', ['recording', 'processing'])
            ->whereIn('consult_id', DB::table('consults')->select('id')->whereIn('status', ['ended', 'closed', 'cancelled']))->orderBy('id')->pluck('consult_id')->each($settle->handle(...));
        // Last: the store is asked here, and when it does not answer the rest is done.
        $this->closeOld($intake, $clock);
        $this->lateFiles($intake, $drop, $clock);
    }

    private function giveUp(Clock $clock): void
    {
        $late = $clock->now()->subMinutes(self::MINUTES);
        RecordingTrack::query()->where('status', PieceStatus::Sealing->value)->whereNull('file_id')->whereNull('clear_deleted_at')->where('ended_at', '<', $late)
            ->orderBy('id')->pluck('id')->each(static fn (string $id) => DB::transaction(static function () use ($id): void {
                $piece = RecordingTrack::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                if ($piece->status === PieceStatus::Sealing->value && $piece->file_id === null) {
                    $piece->forceFill(['status' => PieceStatus::Failed->value, 'failed_reason' => 'no_file'])->save();
                }
            }));
    }

    /** After a week nobody waits any more. That nothing lies in clear is written down only when the store was asked and has nothing. */
    private function closeOld(Intake $intake, Clock $clock): void
    {
        $old = RecordingTrack::query()->where('status', PieceStatus::Failed->value)->whereNull('file_id')->whereNull('clear_deleted_at')
            ->where('created_at', '<', $clock->now()->subDays(self::LATE_DAYS))->orderBy('id')->pluck('id');
        foreach ($old as $id) {
            if ($intake->keys(PieceName::folder($id)) === []) {
                RecordingTrack::query()->whereKey($id)->where('status', PieceStatus::Failed->value)->whereNull('file_id')->update(['clear_deleted_at' => $clock->now()]);
            }
        }
    }

    private function lateFiles(Intake $intake, DropPieces $drop, Clock $clock): void
    {
        $old = $clock->now()->subMinutes(self::MINUTES);
        foreach ($intake->keys(PieceName::FOLDER) as $key => $writtenAt) {
            $id = PieceName::idIn($key);
            $status = $id === null ? null : RecordingTrack::query()->whereKey($id)->value('status');
            if ($id !== null && $status === PieceStatus::Failed->value) {
                // Something lies in clear, also when the piece was closed before.
                RecordingTrack::query()->whereKey($id)->where('status', $status)->whereNotNull('clear_deleted_at')->update(['clear_deleted_at' => null]);
                if (! $this->dropRefused($id, $writtenAt, $drop, $clock)) {
                    SealTrackJob::dispatch($id);
                }
            } elseif (! in_array($status, PieceStatus::unfinished(), true) && ($status !== null || $writtenAt->lessThan($old))) {
                // Sent twice by the backup, or deleted while the recorder still wrote, or no piece of ours at all.
                Log::warning('a clear file nobody waits for was deleted', ['piece' => $id, 'status' => $status]);
                $intake->delete($key);
            }
        }
    }

    /**
     * A film of a patient is deleted unsealed only when the file has lain there for a week AND was refused again and again for a day at
     * least: sealing works, the file is no film. While sealing itself is out of order nothing goes, and somebody is called every day.
     */
    private function dropRefused(string $id, CarbonImmutable $writtenAt, DropPieces $drop, Clock $clock): bool
    {
        if ($writtenAt->greaterThan($clock->now()->subDays(self::LATE_DAYS))) {
            return false;
        }
        $lock = Cache::lock(SealTrackJob::lockOf($id), 600);
        if (! $lock->get()) {
            return false;
        }
        try {
            $piece = RecordingTrack::query()->findOrFail($id);
            $isRefused = $piece->status === PieceStatus::Failed->value && $piece->file_id === null && $piece->seal_refusals >= self::REFUSALS
                && $piece->seal_refused_from?->betweenIncluded($writtenAt, $clock->now()->subHours(self::REFUSED_HOURS)) === true;
            if (! $isRefused) {
                if (Cache::add("calls:clear-piece-waits:{$id}", true, 86400)) {
                    Log::critical('a clear piece of a recording lies there for more than a week and is not sealed', ['piece' => $id, 'refusals' => $piece->seal_refusals]);
                }

                return false;
            }
            $drop->clear($id);
            $piece->forceFill(['clear_deleted_at' => $clock->now(), 'failed_reason' => 'never_sealed'])->save();
            Log::critical('a clear piece of a recording was refused for a week and was deleted', ['piece' => $id, 'refusals' => $piece->seal_refusals]);

            return true;
        } finally {
            $lock->release();
        }
    }
}
