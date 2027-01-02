<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Console;

use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\CloseConsult;
use App\Modules\Prescriptions\Actions\Office\ReadPrivateWarnings;
use App\Modules\Prescriptions\Actions\SignPrescription;
use App\Modules\Prescriptions\Actions\StartChange;
use App\Modules\Prescriptions\Http\Requests\CloseConsultRequest;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Requests\SignRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Signing, changing, cancelling and closing, for the doctor of the consult (plan-WP-17, routes). Each one is JSON with an idempotency key. */
final class SignPrescriptionController
{
    public function sign(SignRequest $request, string $prescription, SignPrescription $sign): JsonResponse
    {
        $signed = $sign->handle(SignedInUser::of($request), strtolower($prescription), $request->wordsHash(), $request->closeReason());

        return new JsonResponse(['signedAt' => $signed->at->toIso8601ZuluString(), 'wasSignedBefore' => $signed->wasThere]);
    }

    public function change(ReasonRequest $request, string $prescription, StartChange $change): JsonResponse
    {
        return new JsonResponse(['versionNo' => $change->handle(SignedInUser::of($request), strtolower($prescription), $request->reason())->version_no], 201);
    }

    public function cancel(ReasonRequest $request, string $prescription, CancelPrescription $cancel): JsonResponse
    {
        return new JsonResponse(['status' => $cancel->byDoctor(SignedInUser::of($request), strtolower($prescription), $request->reason())->status]);
    }

    /** What this doctor was warned of about a medicine the patient has shown to them alone (plan-WP-17 decision 17). */
    public function privateWarnings(Request $request, string $prescription, ReadPrivateWarnings $read): JsonResponse
    {
        return new JsonResponse(['warnings' => $read->forSigner(SignedInUser::of($request), strtolower($prescription))], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function close(CloseConsultRequest $request, string $consult, CloseConsult $close): JsonResponse
    {
        $closed = $close->handle(SignedInUser::of($request), strtolower($consult), $request->kind(), $request->reason());

        return new JsonResponse(['status' => $closed->status, 'closeKind' => $closed->closeKind]);
    }
}
