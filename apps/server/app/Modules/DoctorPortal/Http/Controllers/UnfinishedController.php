<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Http\Controllers;

use App\Core\Auth\Contracts\AdminSurfacePrompts;
use App\Modules\DoctorPortal\Actions\Office\ReadUnfinished;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The list a supervisor ends consults from. The press itself is the door of WP-17. */
final class UnfinishedController
{
    public function __invoke(Request $request, ReadUnfinished $read, AdminSurfacePrompts $prompts): Response
    {
        $user = SignedInUser::of($request);

        return Inertia::render('console/office/unfinished', [
            'rows' => $read->handle($user),
            'reasonMinChars' => ReasonRequest::minimum(),
            'ownStepUp' => $prompts->stepUpOf($user),
        ]);
    }
}
