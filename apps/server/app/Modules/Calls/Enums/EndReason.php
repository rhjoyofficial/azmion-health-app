<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `call_sessions.end_reason` (plan-WP-16, "Every end"). */
enum EndReason: string
{
    case Normal = 'normal';
    case PatientDropped = 'patient_dropped';
    case DoctorDropped = 'doctor_dropped';
    case Network = 'network';
    case Timeout = 'timeout';
    case ServiceDown = 'service_down';
    case ConsentRefused = 'consent_refused';
    case ConsentWithdrawn = 'consent_withdrawn';
    case TimeLimit = 'time_limit';
    case BeforeGate = 'before_gate';
}
