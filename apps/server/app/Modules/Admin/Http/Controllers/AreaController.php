<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\DeleteArea;
use App\Modules\Admin\Actions\ImportAreas;
use App\Modules\Admin\Actions\InvalidAreaImport;
use App\Modules\Admin\Actions\SetCoverage;
use App\Modules\Admin\Actions\UpdateArea;
use App\Modules\Admin\Http\Requests\Areas\AreaReasonRequest;
use App\Modules\Admin\Http\Requests\Areas\ImportAreasRequest;
use App\Modules\Admin\Http\Requests\Areas\SetCoverageRequest;
use App\Modules\Admin\Http\Requests\Areas\UpdateAreaRequest;
use App\Modules\Admin\Models\Area;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use stdClass;

/**
 * AD-34 coverage areas (plan-WP-09 decisions 22 to 24, the routes table): the divisions, the children of one area,
 * the coverage switches, a rename, the import and a delete. Who: `admin.areas.manage` (OPS, ADM) on every route.
 * The page's props are `AreasPageProps` (types/admin-pages.d.ts). Writes answer 303 back to the page with a toast;
 * a stale row is the one stale_write answer (decision 53), an area in use AreaInUse (409 area_in_use).
 */
final class AreaController
{
    /** The levels a page lists below each level. */
    private const array CHILD_LEVEL = ['division' => 'district', 'district' => 'upazila'];

    public function index(): Response
    {
        return $this->page(DB::table('areas as a')->where('a.level', 'division'), null);
    }

    public function children(Area $area): Response
    {
        $level = self::CHILD_LEVEL[(string) $area->level] ?? abort(404);

        return $this->page(
            DB::table('areas as a')->where('a.parent_id', $area->id)->where('a.level', $level),
            ['id' => (string) $area->id, 'nameBn' => (string) $area->name_bn, 'nameEn' => (string) $area->name_en, 'level' => (string) $area->level],
        );
    }

    public function coverage(SetCoverageRequest $request, SetCoverage $setCoverage): RedirectResponse
    {
        try {
            $changed = $setCoverage->handle($request->changes(), $request->reason());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['changes' => [Words::get('admin_areas.error.twice')]]);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_areas.toast.coverage', ['n' => $changed])]);

        return back(303);
    }

    public function update(UpdateAreaRequest $request, Area $area, UpdateArea $updateArea): RedirectResponse
    {
        $updateArea->handle((string) $area->id, $request->values(), $request->version(), $request->reason());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_areas.toast.saved')]);

        return back(303);
    }

    public function destroy(AreaReasonRequest $request, Area $area, DeleteArea $deleteArea): RedirectResponse
    {
        $deleteArea->handle((string) $area->id, $request->reason());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('admin_areas.toast.deleted')]);

        return back(303);
    }

    public function import(ImportAreasRequest $request, ImportAreas $importAreas): RedirectResponse
    {
        try {
            $plan = $request->applies() ? $importAreas->apply($request->csv()) : $importAreas->preview($request->csv());
        } catch (InvalidAreaImport $refused) {
            throw ValidationException::withMessages(['file' => $refused->problems]);
        }

        $counts = ['added' => count($plan->added), 'differences' => count($plan->differences)];
        Inertia::flash('toast', $request->applies()
            ? ['type' => 'success', 'message' => Words::get('admin_areas.import.applied', $counts)]
            : ['type' => 'info', 'message' => Words::get('admin_areas.import.preview_done', $counts)]);

        return back(303);
    }

    /** @param  array{id: string, nameBn: string, nameEn: string, level: string}|null  $parent */
    private function page(Builder $query, ?array $parent): Response
    {
        $rows = $query
            ->select(['a.id', 'a.code', 'a.level', 'a.name_bn', 'a.name_en', 'a.sort', 'a.in_coverage'])
            ->selectRaw("(SELECT count(*) FROM areas c WHERE c.parent_id = a.id AND c.level IN ('district', 'upazila')) AS child_count")
            ->selectRaw("(SELECT count(*) FROM areas c WHERE c.parent_id = a.id AND c.level IN ('district', 'upazila') AND c.in_coverage) AS covered_child_count")
            ->orderBy('a.sort')->orderBy('a.name_en')->orderBy('a.id')
            ->get();

        return Inertia::render('admin/areas/index', [
            'nodes' => $rows->map(fn (stdClass $row): array => self::node($row))->all(),
            'parent' => $parent,
            'actions' => [
                'coverage' => PublicUrl::to('/admin/areas/coverage'),
                'import' => PublicUrl::to('/admin/areas/import'),
            ],
        ]);
    }

    /** @return array<string, mixed> one AreaNodeProp */
    private static function node(stdClass $row): array
    {
        $id = (string) $row->id;

        return [
            'id' => $id,
            'code' => (string) $row->code,
            'level' => (string) $row->level,
            'nameBn' => (string) $row->name_bn,
            'nameEn' => (string) $row->name_en,
            'sort' => (int) $row->sort,
            'inCoverage' => (bool) $row->in_coverage,
            'childCount' => (int) $row->child_count,
            'coveredChildCount' => (int) $row->covered_child_count,
            // One small query a row: a page lists the children of one area (8 divisions, at most about 20 below one).
            'version' => (string) ETag::of('areas', $id),
            'childrenUrl' => isset(self::CHILD_LEVEL[(string) $row->level]) ? PublicUrl::to("/admin/areas/{$id}/children") : null,
            'updateUrl' => PublicUrl::to("/admin/areas/{$id}"),
            'deleteUrl' => PublicUrl::to("/admin/areas/{$id}"),
            'historyUrl' => PublicUrl::to("/admin/areas/{$id}/history"),
        ];
    }
}
