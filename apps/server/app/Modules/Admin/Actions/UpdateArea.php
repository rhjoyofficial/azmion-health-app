<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Renames an area or changes its order (plan-WP-09 decision 23): names bn and en and `sort`, with a reason and an
 * audit row; level, parent and code never change (WP-05 R13, the database refuses it too). The row version the page
 * showed is checked first (decision 53), the new one comes from ETag::touch(). A save that changes nothing writes
 * nothing. One transaction, retried once on a serialization failure.
 */
final readonly class UpdateArea
{
    public function __construct(private AuditLogger $audit, private CachedAreaTree $areas) {}

    /**
     * @param  array{name_bn: string, name_en: string, sort: int}  $values
     * @return string the row's version after the save
     *
     * @throws StaleWrite
     * @throws ModelNotFoundException<Area>
     */
    public function handle(string $areaId, array $values, string $version, string $reason): string
    {
        return DB::transaction(function () use ($areaId, $values, $version, $reason): string {
            $current = ETag::check('areas', $areaId, $version);
            $area = Area::query()->findOrFail($areaId);
            $before = ['name_bn' => (string) $area->name_bn, 'name_en' => (string) $area->name_en, 'sort' => (int) $area->sort];
            $after = ['name_bn' => $values['name_bn'], 'name_en' => $values['name_en'], 'sort' => $values['sort']];
            if ($before === $after) {
                return $current;
            }

            DB::table('areas')->where('id', $area->id)->update($after);
            $new = ETag::touch('areas', $area->id);
            $this->audit->audit('area.updated', $area, $before, $after, $reason);
            $this->areas->changing();

            return $new;
        }, 2);
    }
}
