<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Settings\SettingsService;

/** How bad it was, as the table knows it (spec/02 incidents). The reporter's word; the medical lead looks into it. */
enum IncidentSeverity: string
{
    case NearMiss = 'near_miss';
    case Low = 'low';
    case Moderate = 'moderate';
    case Severe = 'severe';
    case Death = 'death';

    /** @return list<string> those that are told to the admins and the medical lead at once, and stand on the desk until somebody has them */
    public static function atOnce(): array
    {
        return array_values(app(SettingsService::class)->list('incidents.tell_at_once'));
    }
}
