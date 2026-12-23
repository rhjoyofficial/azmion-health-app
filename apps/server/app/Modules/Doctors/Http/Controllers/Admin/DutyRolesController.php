<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Actions\Roster\SetDoctorDutyRoles;
use App\Modules\Doctors\Http\Requests\Roster\DutyRolesRequest;
use App\Modules\Doctors\Models\Doctor;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** The duty roles of one doctor, saved from the tab `duty` of AD-12 (plan-WP-11 decision 57). */
final class DutyRolesController
{
    public function update(DutyRolesRequest $request, Doctor $doctor, SetDoctorDutyRoles $set): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        /** @var list<string> $roles */
        $roles = array_values((array) $request->validated('roles'));
        $set->handle($actor, $doctor, $roles, (string) $request->validated('expected'), $request->reason());
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('roster.toast.roles_saved')]);

        return new RedirectResponse(PublicUrl::to("/admin/doctors/{$doctor->id}?tab=duty"), 303);
    }
}
