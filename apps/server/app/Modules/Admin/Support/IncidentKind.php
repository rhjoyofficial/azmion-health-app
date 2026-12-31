<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** What an incident is about (plan-WP-19 decision 26): a list to choose from, so that the medical lead can sort. It judges nothing. */
enum IncidentKind: string
{
    case Medication = 'medication';
    case WrongPerson = 'wrong_person';
    case Delay = 'delay';
    case Communication = 'communication';
    case EmergencyAccess = 'emergency_access';
    case Technical = 'technical';
    case Privacy = 'privacy';
    case Other = 'other';
}
