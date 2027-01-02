<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Core\Reports\Sight;
use App\Modules\DoctorPortal\Actions\Numbers\ReadNumbers;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The numbers of a doctor: the own ones on the console, and those of anybody for the roles of the office that may see all (spec/03 M10). */
final class NumbersController
{
    /** Letter A of `doctor_portal.performance.read`; every other role with the key sees the own numbers only. The approver sees no small one. */
    private const array ROWS = ['ML', 'ADM'];

    private const array SUMS = ['APR'];

    public function own(Request $request, ReadNumbers $read): Response
    {
        $doctorId = ApprovedDoctor::idOf(SignedInUser::of($request)) ?? throw new NotFoundHttpException;

        return Inertia::render('console/performance/index', ['numbers' => $read->handle($doctorId)]);
    }

    public function ofDoctor(Request $request, string $doctor, ReadNumbers $read, PermissionSet $permissions): Response
    {
        $sight = Sight::of($permissions->rolesFor(SignedInUser::of($request)), self::ROWS, self::SUMS);
        $name = $sight === null ? null
            : DB::table('doctors')->where('id', strtolower($doctor))->whereNotNull('approved_at')->value('full_name');
        if (! is_string($name)) {
            throw new NotFoundHttpException;
        }

        return Inertia::render('admin/doctors/performance', ['name' => $name, 'back' => '/admin/doctors/'.strtolower($doctor), 'numbers' => $read->handle(strtolower($doctor), $sight === Sight::Sums)]);
    }
}
