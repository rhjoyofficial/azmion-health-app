<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Accounts\Support\LegalHolds;
use App\Modules\Admin\Models\Incident;
use Illuminate\Support\Facades\DB;

/**
 * The one class that ends an incident with its lines after `retention.incidents.years` (plan-WP-24, 024015). It opens
 * `dorodi.incident_retention` for one incident at a time; the nightly deletion of WP-25 calls it. LegalHolds is asked first, and the
 * database asks again, and also whether it was closed more than a year ago: `incident_may_go()`.
 */
final readonly class IncidentRetentionDoor
{
    private const string FLAG = 'dorodi.incident_retention';

    public function __construct(private LegalHolds $holds) {}

    /** @return bool false: it is gone already, or a legal hold stands on it */
    public function end(string $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $incident = Incident::query()->whereKey($id)->lockForUpdate()->first();
            if ($incident === null || ($incident->person_id !== null && $this->holds->blocks($incident->person_id))) {
                return false;
            }
            DB::select('SELECT set_config(?, ?, true)', [self::FLAG, 'on']);
            $isEnded = $incident->delete() === true;
            DB::select('SELECT set_config(?, ?, true)', [self::FLAG, '']);

            return $isEnded;
        }, 2);
    }
}
