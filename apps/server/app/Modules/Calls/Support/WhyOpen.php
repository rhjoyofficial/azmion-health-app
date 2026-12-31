<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;

/** Why the two may hear each other now, as far as the recording is concerned (plan-WP-16 decisions 8 and 26); null: not yet. */
final class WhyOpen
{
    public function __construct(private readonly PracticeLock $door) {}

    public function now(CallSession $session, Consult $consult, RecorderNow $recorder): ?GateReason
    {
        return match (true) {
            $this->door->isWithoutRecorder() => GateReason::Practice,
            $consult->recording_mode === RecordingWish::OFF => GateReason::ModeOff,
            $recorder->isWished && $recorder->soundRuns => GateReason::Recording,
            $recorder->isWished && $session->recorder_waived_at !== null => GateReason::WithoutRecorder,
            default => null,
        };
    }
}
