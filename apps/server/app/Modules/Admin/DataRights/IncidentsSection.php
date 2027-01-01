<?php

declare(strict_types=1);

namespace App\Modules\Admin\DataRights;

use App\Core\DataRights\ErasureContext;
use App\Core\DataRights\ErasureReport;
use App\Core\DataRights\ExportBundle;
use App\Core\DataRights\PersonDataSection;
use Illuminate\Support\Facades\DB;

/**
 * The incidents about a patient (plan-WP-24, "Personal data map"). An erasure keeps them with their words for `retention.incidents.years`:
 * what went wrong with somebody's care must stay readable. The erasure empties the person and their login, so nothing leads from here to a
 * name or a number. After the years IncidentRetentionDoor ends them.
 */
final class IncidentsSection implements PersonDataSection
{
    public const string KEY = 'admin.incidents';

    private const string WHY = 'what went wrong with the care of a patient, retention.incidents.years, plan-WP-24 decision 16';

    public function key(): string
    {
        return self::KEY;
    }

    public function tables(): array
    {
        return ['incidents', 'incident_events'];
    }

    /** An operations record of the office: none of it is exported. */
    public function export(string $personId, ExportBundle $bundle): void {}

    public function erase(string $personId, ErasureContext $ctx): ErasureReport
    {
        $incidents = DB::table('incidents')->where('person_id', $personId);

        return (new ErasureReport)->kept('incidents', $incidents->count(), self::WHY)
            ->kept('incident_events', DB::table('incident_events')->whereIn('incident_id', $incidents->select('id'))->count(), self::WHY);
    }
}
