<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Recording;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Events\RecordingFinished;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\CallNotices;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\OpenPiece;
use App\Modules\Calls\Support\RecordingClocks;
use App\Modules\Calls\Support\RecordingGap;
use Illuminate\Support\Facades\DB;

/**
 * Finds the end of a recording (plan-WP-16, "States"). The consult never began: nothing of it is kept, whoever waited alone or said no
 * was not in a consult. It is over: the clocks begin, and when every piece has its end the word is written, `ready`, `partial` with the
 * length of the hole, or `failed`. A piece that comes late may still change the word.
 */
final class SettleRecording
{
    private const array SETTLED = ['ready', 'partial', 'failed'];

    public function __construct(
        private readonly ConsultRows $rows,
        private readonly DropPieces $drop,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(string $consultId): void
    {
        $dropped = DB::transaction(function () use ($consultId): ?string {
            $consult = $this->rows->lock($consultId);
            $recording = Recording::query()->where('consult_id', $consultId)->lockForUpdate()->first();
            if ($recording === null || $recording->status === 'deleted') {
                return null;
            }
            if ($consult->status === ConsultStatus::Cancelled->value) {
                return $recording->id;
            }
            if ($consult->ended_at !== null) {
                $this->settle($consult, $recording);
            }

            return null;
        }, 3);
        if ($dropped !== null) {
            $this->dropAll($dropped);
        }
    }

    private function settle(Consult $consult, Recording $recording): void
    {
        $end = $consult->ended_at ?? $this->clock->now();
        if ($recording->ended_at === null) {
            $recording->forceFill([
                'ended_at' => $end, 'retention_until' => RecordingClocks::soundUntil($this->settings, $end), 'patient_replay_until' => RecordingClocks::patientUntil($this->settings, $end),
                'video_retention_until' => $recording->mode === 'audio_video' ? RecordingClocks::pictureUntil($this->settings, $end) : null,
            ]);
        }
        $pieces = RecordingTrack::query()->where('recording_id', $recording->id)->get(['id', 'status', 'started_at']);
        if ($recording->status === 'not_recorded') {
            if ($pieces->every('started_at', null)) {
                $recording->save();

                return;
            }
            // The recorder came back so shortly before the end that no look saw it run.
            $recording->forceFill(['status' => 'processing', 'not_recorded_reason' => null]);
        }
        $before = $recording->status;
        if ($pieces->contains(static fn (RecordingTrack $one): bool => in_array($one->status, PieceStatus::unfinished(), true))) {
            $recording->forceFill(['status' => in_array($before, self::SETTLED, true) ? $before : 'processing'])->save();

            return;
        }
        $gap = RecordingGap::of($recording);
        $status = match (true) {
            ! $pieces->contains('status', PieceStatus::Complete->value) => 'failed',
            $gap > 0 => 'partial',
            default => 'ready',
        };
        $recording->forceFill(['status' => $status, 'gap_ms' => $gap])->save();
        if ($status === $before) {
            return;
        }
        $this->audit->audit('recording.settled', $recording, ['status' => $before], ['status' => $status, 'gap_ms' => $gap]);
        if ($status !== 'ready') {
            $this->notices->officeNotRecorded($consult);
        }
        $until = $recording->patient_replay_until;
        if ($status !== 'failed' && $until?->greaterThan($this->clock->now()) === true && ! OpenPiece::isShutByPatient($consult->id)) {
            $this->notices->recordingReady($consult, $until);
        }
        $event = new RecordingFinished($consult->id, $recording->id, $status);
        DB::afterCommit(static fn () => event($event));
    }

    private function dropAll(string $recordingId): void
    {
        $this->drop->handle($recordingId, 'the consult never began');
        DB::transaction(function () use ($recordingId): void {
            $recording = Recording::query()->whereKey($recordingId)->lockForUpdate()->firstOrFail();
            if ($recording->status !== 'deleted') {
                $before = $recording->status;
                $recording->forceFill(['status' => 'deleted', 'deleted_at' => $this->clock->now()])->save();
                $this->audit->audit('recording.deleted', $recording, ['status' => $before], ['status' => 'deleted'], 'the consult never began');
            }
        }, 3);
    }
}
