<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\PieceStatus;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Models\RecordingTrack;

/**
 * What both pages say about the recording (plan-WP-16 decision 26). It comes from our rows alone: a page never works out for itself that
 * a call is recorded.
 */
final class RecordingShown
{
    public function __construct(private readonly PracticeLock $door) {}

    /** @return 'practice'|'off'|'waits'|'runs'|'again'|'without'|null null: nothing to say yet, or any more */
    public function of(Consult $consult, ?CallSession $open): ?string
    {
        return match (true) {
            $open === null => null,
            $this->door->isWithoutRecorder() => 'practice',
            $consult->recording_mode === RecordingWish::OFF && $open->consent_agreed_at === null => 'off',
            $open->recorder_asked_at === null => null,
            RecordingTrack::query()->where('call_session_id', $open->id)->where('kind', 'audio')->where('status', PieceStatus::Active->value)->exists() => 'runs',
            $open->gate_opened_at === null || ConsentTalk::runs($open) => 'waits',
            $consult->recording_mode === RecordingWish::OFF => 'off',
            $open->recorder_waived_at !== null && ! RecordingTrack::query()->where('call_session_id', $open->id)->whereNotNull('started_at')->exists() => 'without',
            default => 'again',
        };
    }
}
