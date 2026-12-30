<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\LiveKit\RecorderJob;
use App\Modules\Calls\Support\LiveKit\RoomView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * One piece of a recording, moved by what the recorder says (plan-WP-16 decision 23). The caller holds the lock on the consult and on
 * the pieces. A piece runs only when both say so: the list of jobs, and the place of the job in the room.
 */
final class PieceSteps
{
    /** So long an answer that got lost may take to show up in the list of jobs. */
    private const int ANSWER_SECONDS = 10;

    /** So long after its start a job may be missing among the places of the room. */
    private const int PLACE_SECONDS = 5;

    /**
     * @param  Collection<int, RecordingTrack>  $pieces  asked or active
     * @param  list<RecorderJob>  $jobs
     * @param  RoomView|null  $view  null: the room is gone
     */
    public static function follow(Collection $pieces, array $jobs, ?RoomView $view, CarbonImmutable $at): void
    {
        $byId = $byPiece = [];
        foreach ($jobs as $job) {
            $byId[$job->id] = $job;
            if ($job->pieceId !== null) {
                $byPiece[$job->pieceId] = $job;
            }
        }
        foreach ($pieces as $piece) {
            self::one($piece, $byId[$piece->egress_id ?? ''] ?? $byPiece[$piece->id] ?? null, $view, $at);
        }
    }

    private static function one(RecordingTrack $piece, ?RecorderJob $job, ?RoomView $view, CarbonImmutable $at): void
    {
        if ($job === null) {
            if ($piece->status === PieceStatus::Active->value) {
                // The call server lost its memory. The file may come all the same.
                self::stopped($piece, null, $at);
            } elseif ($piece->created_at->diffInSeconds($at) >= self::ANSWER_SECONDS) {
                self::failed($piece, 'no_answer', $at);
            }

            return;
        }
        $piece->egress_id ??= $job->id;
        $piece->started_at ??= $job->startedAt;
        if ($job->hasEnded) {
            // The word "failed" does not mean that there is no file (measured): only a job that never wrote a second has none.
            $job->startedAt === null && $job->file === null ? self::failed($piece, 'recorder_failed', $at) : self::stopped($piece, $job, $at);

            return;
        }
        if ($job->startedAt === null) {
            return;
        }
        $hasPlace = $view?->find($job->id) !== null;
        if (! $hasPlace && ($view === null || $job->startedAt->diffInSeconds($at) >= self::PLACE_SECONDS)) {
            self::stopped($piece, $job, $at);

            return;
        }
        $piece->status = PieceStatus::Active->value;
        $piece->save();
    }

    private static function stopped(RecordingTrack $piece, ?RecorderJob $job, CarbonImmutable $at): void
    {
        $from = $piece->started_at;
        $end = $job->endedAt ?? $at;
        $piece->forceFill([
            'status' => PieceStatus::Sealing->value, 'ended_at' => $from !== null && $end->lessThan($from) ? $from : $end, 'intake_key' => $job->file ?? $piece->intake_key,
        ])->save();
    }

    public static function failed(RecordingTrack $piece, string $reason, CarbonImmutable $at): void
    {
        $piece->forceFill(['status' => PieceStatus::Failed->value, 'failed_reason' => $reason, 'ended_at' => $piece->started_at === null ? null : max($piece->started_at, $at)])->save();
    }
}
