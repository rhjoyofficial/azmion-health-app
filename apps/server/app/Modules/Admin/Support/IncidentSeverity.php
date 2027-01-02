<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Settings\SettingsService;

/** How bad it was, as the table knows it (spec/02 incidents), from the least to the worst. The reporter's word first; it may turn out worse. */
enum IncidentSeverity: string
{
    case NearMiss = 'near_miss';
    case Low = 'low';
    case Moderate = 'moderate';
    case Severe = 'severe';
    case Death = 'death';

    /** @return list<string> */
    public static function worseThan(string $severity): array
    {
        $all = array_column(self::cases(), 'value');

        return array_slice($all, (int) array_search($severity, $all, true) + 1);
    }

    /** @return list<string> those that are told to the admins and the medical lead at once, and stand on the desk until somebody has them */
    public static function atOnce(): array
    {
        return array_map(strval(...), app(SettingsService::class)->list('incidents.tell_at_once'));
    }
}
