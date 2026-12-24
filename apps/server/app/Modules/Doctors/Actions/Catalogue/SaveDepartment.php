<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Catalogue;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Ui\Words;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Support\Catalogue;
use App\Modules\Doctors\Support\CatalogueCache;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a department, renames it, moves it or switches it off (plan-WP-11 decision 25). It is never deleted, and it goes off
 * only when no active speciality is left in it.
 *
 * @phpstan-type DepartmentValues array{name_en: string, name_bn: string, sort: int, is_active: bool}
 */
final class SaveDepartment
{
    public function __construct(private readonly AuditLogger $audit, private readonly CatalogueCache $cache) {}

    /** @param  DepartmentValues  $values */
    public function create(array $values): Department
    {
        return DB::transaction(function () use ($values): Department {
            Catalogue::lock();
            Catalogue::assertNamesFree('departments', $values, null);
            $department = Department::query()->create($values);
            $this->audit->audit('department.created', $department, [], $values);
            $this->cache->changing();

            return $department;
        }, 3);
    }

    /**
     * @param  DepartmentValues  $values
     *
     * @throws StaleWrite
     * @throws ModelNotFoundException<Department>
     * @throws ValidationException on a name, reason or is_active
     */
    public function update(string $departmentId, array $values, string $version, ?string $reason): void
    {
        DB::transaction(function () use ($departmentId, $values, $version, $reason): void {
            Catalogue::lock();
            $department = Department::query()->findOrFail($departmentId);
            ETag::check('departments', $department->id, $version);
            $before = ['name_en' => $department->name_en, 'name_bn' => $department->name_bn, 'sort' => $department->sort, 'is_active' => $department->is_active];
            if ($before === $values) {
                return;
            }
            Catalogue::assertNamesFree('departments', $values, $department->id);
            if ($before['is_active'] && ! $values['is_active']) {
                $reason = Catalogue::assertReason($reason);
                $active = DB::table('specialities')->where('department_id', $department->id)->where('is_active', true)->count();
                if ($active > 0) {
                    throw ValidationException::withMessages(['is_active' => [Words::get('fees.error.department_in_use', ['n' => $active])]]);
                }
            }

            DB::table('departments')->where('id', $department->id)->update($values);
            ETag::touch('departments', $department->id);
            $this->audit->audit(self::action($before['is_active'], $values['is_active']), $department, $before, $values, $reason);
            $this->cache->changing();
        }, 3);
    }

    private static function action(bool $was, bool $is): string
    {
        return $was === $is ? 'department.updated' : ($is ? 'department.switched_on' : 'department.switched_off');
    }
}
