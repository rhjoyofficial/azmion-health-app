<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Time\Clock;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Jobs\SealTrackJob;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\PieceSteps;
use Illuminate\Support\Facades\DB;

/**
 * The room is shut: every job is asked to finish, and what it wrote goes on to be sealed. Asked when the room closes, and every minute as
 * long as a piece has not found its end.
 */
final class FollowPieces
{
    public function __construct(private readonly Recorder $recorder, private readonly ConsultRows $rows, private readonly Clock $clock) {}

    public function handle(CallSession $session): void
    {
        $open = RecordingTrack::query()->where('call_session_id', $session->id)->whereIn('status', PieceStatus::open())->exists();
        if ($open && $session->ended_at !== null) {
            $this->end($session);
        }
        $this->seal($session->id);
    }

    /** One job for each piece the recorder has finished. Twice does no harm. */
    public function seal(string $sessionId): void
    {
        RecordingTrack::query()->where('call_session_id', $sessionId)->where('status', PieceStatus::Sealing->value)->orderBy('id')->pluck('id')
            ->each(static fn (string $id) => SealTrackJob::dispatch($id));
    }

    private function end(CallSession $session): void
    {
        try {
            $jobs = $this->recorder->jobs($session->livekit_room);
            foreach ($jobs as $job) {
                if (! $job->hasEnded) {
                    $this->recorder->stop($job->id);
                }
            }
            $jobs = $this->recorder->jobs($session->livekit_room);
        } catch (CallServerAway) {
            return;
        }
        DB::transaction(function () use ($session, $jobs): void {
            $this->rows->lock($session->consult_id);
            $pieces = RecordingTrack::query()->where('call_session_id', $session->id)->whereIn('status', PieceStatus::open())->orderBy('id')->lockForUpdate()->get();
            PieceSteps::follow($pieces, $jobs, null, $this->clock->now());
        }, 3);
    }
}
