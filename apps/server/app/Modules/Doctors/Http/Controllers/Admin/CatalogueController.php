<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Admin;

use App\Core\Ui\Words;
use App\Modules\Doctors\Actions\Catalogue\SaveDepartment;
use App\Modules\Doctors\Actions\Catalogue\SaveSpeciality;
use App\Modules\Doctors\Http\Requests\Catalogue\SaveDepartmentRequest;
use App\Modules\Doctors\Http\Requests\Catalogue\SaveSpecialityRequest;
use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** The writes of the list of departments and specialities on AD-13 (plan-WP-11 decision 25): key `doctors.specialities.manage`. */
final class CatalogueController
{
    public function storeDepartment(SaveDepartmentRequest $request, SaveDepartment $save): RedirectResponse
    {
        $save->create($request->values());

        return self::back('fees.toast.department_saved');
    }

    public function updateDepartment(SaveDepartmentRequest $request, Department $department, SaveDepartment $save): RedirectResponse
    {
        $save->update($department->id, $request->values(), $request->version(), $request->reason());

        return self::back('fees.toast.department_saved');
    }

    public function storeSpeciality(SaveSpecialityRequest $request, SaveSpeciality $save): RedirectResponse
    {
        $save->create($request->values());

        return self::back('fees.toast.speciality_saved');
    }

    public function updateSpeciality(SaveSpecialityRequest $request, Speciality $speciality, SaveSpeciality $save): RedirectResponse
    {
        $save->update($speciality->id, $request->values(), $request->version(), $request->reason());

        return self::back('fees.toast.speciality_saved');
    }

    private static function back(string $words): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get($words)]);

        return back(303);
    }
}
