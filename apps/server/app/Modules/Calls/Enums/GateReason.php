<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `call_sessions.gate_reason`: why the two may hear each other (plan-WP-16 decision 8). */
enum GateReason: string
{
    case Recording = 'recording';
    /** Somebody made a rule that this kind of consult is not recorded. Never written because there is no recorder. */
    case ModeOff = 'mode_off';
    case WithoutRecorder = 'without_recorder';
    /** 16a: a practice machine without a recorder. Two locks stand before it (PracticeLock). */
    case Practice = 'practice';
}
