<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Admin;

use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\CloseForDoctor;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;

/** What the office may do for a doctor who cannot (plan-WP-17 decisions 24 and 26): both ask for a fresh second step and a reason. */
final class OfficePrescriptionController
{
    public function closeForDoctor(ReasonRequest $request, string $consult, CloseForDoctor $close): JsonResponse
    {
        return new JsonResponse(['status' => $close->handle(SignedInUser::of($request), strtolower($consult), $request->reason())->status]);
    }

    public function cancel(ReasonRequest $request, string $prescription, CancelPrescription $cancel): JsonResponse
    {
        return new JsonResponse(['status' => $cancel->byOffice(SignedInUser::of($request), strtolower($prescription), $request->reason())->status]);
    }
}
