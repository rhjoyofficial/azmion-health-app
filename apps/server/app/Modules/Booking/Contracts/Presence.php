<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/** The four answers of CallPresence. `Unknown` judges nobody. */
enum Presence: string
{
    case Unknown = 'unknown';
    case Both = 'both';
    case DoctorMissing = 'doctor_missing';
    case PatientMissing = 'patient_missing';
}
