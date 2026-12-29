<?php

declare(strict_types=1);

namespace App\Modules\Calls\Enums;

/** `call_participants.role` of a person (plan-WP-16 decision 6). The place of a computer (`ai_agent`) comes with WP-20 and is no case. */
enum CallRole: string
{
    case Patient = 'patient';
    case Guardian = 'guardian';
    case Caregiver = 'caregiver';
    case FamilyAdult = 'family_adult';
    case Invitee = 'invitee';
    case HealthWorker = 'health_worker';
    case Doctor = 'doctor';

    /** Came with a code: a guest, who never stands for the patient. */
    public function isGuest(): bool
    {
        return $this === self::Invitee || $this === self::FamilyAdult;
    }
}
