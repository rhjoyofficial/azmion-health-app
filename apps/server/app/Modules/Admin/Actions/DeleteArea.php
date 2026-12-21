<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes an area nothing uses (plan-WP-09 decision 23). The database decides "in use": the RESTRICT foreign keys
 * (persons, bookings, helplines, hospitals and the areas below it) and the guards areas_partner_served_guard
 * (partners.areas_served) and areas_setting_scope_delete_guard (an override or a scoped grant, decision 6). Any of them
 * answers AreaInUse (409 area_in_use). There is no "inactive" state: coverage is the only switch. The row is locked
 * first, so an area added below it meanwhile waits and then meets the foreign key. One audit row with the reason.
 */
final readonly class DeleteArea
{
    /** SQLSTATE of a foreign key (23503) and of a guard that refuses with restrict_violation (23001). */
    private const array IN_USE = ['23503', '23001'];

    public function __construct(private AuditLogger $audit, private CachedAreaTree $areas) {}

    /**
     * @throws AreaInUse
     * @throws ModelNotFoundException<Area>
     */
    public function handle(string $areaId, string $reason): void
    {
        try {
            DB::transaction(function () use ($areaId, $reason): void {
                $area = Area::query()->whereKey($areaId)->lockForUpdate()->firstOrFail();
                if (DB::table('areas')->where('parent_id', $area->id)->exists()) {
                    throw new AreaInUse;
                }

                $this->audit->audit('area.deleted', $area, [
                    'code' => (string) $area->code, 'level' => (string) $area->level,
                    'name_bn' => (string) $area->name_bn, 'name_en' => (string) $area->name_en,
                ], [], $reason);
                DB::table('areas')->where('id', $area->id)->delete();
                $this->areas->changing();
            }, 2);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), self::IN_USE, true)) {
                throw new AreaInUse;
            }

            throw $e;
        }
    }
}
