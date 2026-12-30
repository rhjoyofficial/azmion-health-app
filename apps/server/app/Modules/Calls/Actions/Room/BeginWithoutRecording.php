<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\Recording;
use App\Modules\Calls\Models\RecordingTrack;
use App\Modules\Calls\Support\CallNotices;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RecordingClocks;
use App\Modules\Calls\Support\RecordingWish;
use App\Modules\Calls\Support\StorageRoom;
use Illuminate\Support\Facades\DB;

/**
 * The recorder does not work, and a patient may need the doctor now (plan-WP-16 decision 26, Question 2): after `recordings.wait_seconds`
 * the doctor may begin without a recording. Both pages say so, the office is told at once, and every look goes on trying.
 */
final class BeginWithoutRecording
{
    public function __construct(
        private readonly PracticeLock $door,
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly RecordingWish $wish,
        private readonly ConsentHolds $consent,
        private readonly StorageRoom $room,
        private readonly LookAtRoom $look,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem not_started, recorder_not_ready (409), call_service_unavailable (503) */
    public function handle(User $doctor, string $consultId): void
    {
        $this->door->assertOpen();
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));
        $hasRoom = $this->room->isEnough();
        $sessionId = DB::transaction(function () use ($doctor, $consultId, $hasRoom): string {
            $consult = $this->rows->lock($consultId);
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            $session = $this->rows->openSession($consultId);
            if ($session === null || $session->started_at === null) {
                throw new CallProblem('not_started');
            }
            if (($session->gate_opened_at === null || ConsentTalk::runs($session)) && $session->recorder_waived_at === null) {
                if (! $this->mayBegin($session, $consult, $hasRoom)) {
                    // Still trying: a few seconds more and the button is there.
                    throw new CallProblem('recorder_not_ready');
                }
                $this->write($session, $consult, $hasRoom);
            }

            return $session->id;
        }, 3);
        if (! $this->look->handle($sessionId)) {
            throw CallProblem::away();
        }
    }

    /** May the doctor begin without a recording now? Asked by the page too. */
    public function mayBegin(CallSession $session, Consult $consult, bool $hasRoom): bool
    {
        return ($session->gate_opened_at === null || ConsentTalk::runs($session)) && $session->recorder_asked_at !== null && $this->wish->kinds($consult, $session) !== []
            // By voice nobody agreed to anything that is not on the recording (decision 24).
            && $this->consent->holds($consult->booking_id, $consult->consent_record_id)
            && (! $hasRoom || $session->recorder_asked_at->diffInSeconds($this->clock->now()) >= $this->settings->int('recordings.wait_seconds'));
    }

    private function write(CallSession $session, Consult $consult, bool $hasRoom): void
    {
        $at = $this->clock->now();
        $reason = $this->why($session, $hasRoom);
        $session->forceFill(['recorder_waived_at' => $at])->save();
        $recording = Recording::query()->where('consult_id', $consult->id)->lockForUpdate()->first();
        if ($recording === null) {
            $recording = Recording::query()->create(['consult_id' => $consult->id, 'mode' => $consult->recording_mode, 'status' => 'not_recorded', 'not_recorded_reason' => $reason,
                'retention_until' => RecordingClocks::soundUntil($this->settings, $at)])->refresh();
        } elseif ($recording->status === 'recording' && ! RecordingTrack::query()->where('recording_id', $recording->id)->whereNotNull('started_at')->exists()) {
            $recording->forceFill(['status' => 'not_recorded', 'not_recorded_reason' => $reason])->save();
        }
        $this->audit->audit('call.without_recording', $session, [], ['reason' => $reason]);
        $this->notices->officeNotRecorded($consult);
    }

    private function why(CallSession $session, bool $hasRoom): string
    {
        if (! $hasRoom) {
            return 'disk_full';
        }
        $last = RecordingTrack::query()->where('call_session_id', $session->id)->where('status', PieceStatus::Failed->value)->orderByDesc('id')->value('failed_reason');

        return in_array($last, ['recorder_full', 'no_answer'], true) ? $last : 'recorder_away';
    }
}
