<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** How bad it was, as the table knows it (spec/02 incidents). The reporter's word; the medical lead looks into it. */
enum IncidentSeverity: string
{
    case NearMiss = 'near_miss';
    case Low = 'low';
    case Moderate = 'moderate';
    case Severe = 'severe';
    case Death = 'death';
}
