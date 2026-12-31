<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Actions\Incidents\ReportIncident;
use App\Modules\Support\Contracts\IncidentChoices;

final readonly class ChoicesOfIncidents implements IncidentChoices
{
    public function kinds(): array
    {
        return array_column(IncidentKind::cases(), 'value');
    }

    public function severities(): array
    {
        return array_column(IncidentSeverity::cases(), 'value');
    }

    public function wordsMin(): int
    {
        return ReportIncident::WORDS_MIN;
    }
}
