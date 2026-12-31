<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

/** Where a doctor stood when they opened a record in an emergency (`emergency_accesses.context_type`). */
enum EmergencyPlace: string
{
    case Consult = 'consult';
    case QueueEntry = 'queue_entry';
    case CriticalAlert = 'critical_alert';
    case DoctorChat = 'doctor_chat';
}
