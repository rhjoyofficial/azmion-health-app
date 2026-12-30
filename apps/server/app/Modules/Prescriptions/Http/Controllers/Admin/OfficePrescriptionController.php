<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\CloseForDoctor;
use App\Modules\Prescriptions\Actions\Office\ReadForOffice;
use App\Modules\Prescriptions\Actions\Office\ReadPrivateWarnings;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Http\Support\WordsJson;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\OwnSide;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the office may do with a prescription (plan-WP-17 decisions 20, 24 and 26). The medical lead is staff and comes through the admin
 * area; a supervisor is a doctor and comes through the console, where only reading and "close for a doctor" exist. Every one of them needs a
 * written reason; closing and cancelling a fresh second step too.
 */
final readonly class OfficePrescriptionController
{
    public function __construct(private PermissionSet $permissions) {}

    /** The page shows the number and asks for the reason. The words come only with the reason, in the answer to `read`. */
    public function show(Request $request, string $prescription, OwnSide $sides, ConsultStates $consults): Response
    {
        $this->assertOffice($request);
        $row = Prescription::query()->findOrFail(strtolower($prescription));
        abort_if($row->status === 'draft', 404);
        $viewer = SignedInUser::of($request);

        $isConsole = $request->routeIs('console.*');
        $here = $isConsole ? '/console/office/prescriptions' : '/admin/prescriptions';

        return Inertia::render($isConsole ? 'console/office/prescription' : 'admin/prescriptions/show', [
            'number' => $row->number,
            'reasonMinChars' => app(SettingsService::class)->int('rx.amend_reason_min_chars'),
            'actions' => [
                'read' => PublicUrl::to("{$here}/{$row->id}/read"),
                'privateWarnings' => ! $isConsole && ReadPrivateWarnings::exist($row->id) ? PublicUrl::to("{$here}/{$row->id}/private-warnings") : null,
                // A doctor holds the right to cancel too, for the own ones: that is another door (OwnPrescriptionController). Nobody is offered
                // the prescription of their own side: the answer would be no.
                'cancel' => ! $isConsole && $row->status !== 'cancelled' && Gate::forUser($viewer)->allows(RxPermissions::CANCEL) && ! $sides->isOwn($viewer, $consults->get($row->consult_id))
                    ? PublicUrl::to("{$here}/{$row->id}/cancel") : null,
            ],
        ]);
    }

    /** In the body and not in the address: a reason in an address stands in the log of every web server on the way. */
    public function read(ReasonRequest $request, string $prescription, ReadForOffice $read): JsonResponse
    {
        $this->assertOffice($request);

        return new JsonResponse(['versions' => array_map(static fn (array $one): array => [
            'status' => $one['version']->status,
            'signedAt' => $one['version']->signed_at?->toIso8601ZuluString(),
            'changeReason' => $one['version']->amend_reason,
            'cancelledAt' => $one['version']->cancelled_at?->toIso8601ZuluString(),
            'cancelReason' => $one['version']->cancel_reason,
            'words' => WordsJson::of($one['patient']),
            'record' => ['facts' => $one['record']->facts, 'answers' => $one['record']->answers, 'warnings' => $one['record']->warnings],
        ], $read->handle(SignedInUser::of($request), strtolower($prescription), $request->reason()))]);
    }

    /** The private part of the warnings, with a reason of its own: the medical lead alone (decision 17). */
    public function privateWarnings(ReasonRequest $request, string $prescription, ReadPrivateWarnings $read): JsonResponse
    {
        $this->assertOffice($request);

        return new JsonResponse(['warnings' => $read->forLead(SignedInUser::of($request), strtolower($prescription), $request->reason())], 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * The rights alone do not say it: who helps in a consult may read there too. This door is for these two (spec/03, "SUP and ML R"), and
     * for a supervisor only while they are an approved doctor.
     */
    private function assertOffice(Request $request): void
    {
        $user = SignedInUser::of($request);
        $roles = $this->permissions->rolesFor($user);
        abort_unless($request->routeIs('console.*') ? in_array('SUP', $roles, true) && ApprovedDoctor::idOf($user) !== null : in_array('ML', $roles, true), 403);
    }

    public function closeForDoctor(ReasonRequest $request, string $consult, CloseForDoctor $close): JsonResponse
    {
        $this->assertOffice($request);

        return new JsonResponse(['status' => $close->handle(SignedInUser::of($request), strtolower($consult), $request->reason())->status]);
    }

    public function cancel(ReasonRequest $request, string $prescription, CancelPrescription $cancel): JsonResponse
    {
        // The key alone is not enough: every doctor holds it, for the own ones.
        $this->assertOffice($request);

        return new JsonResponse(['status' => $cancel->byOffice(SignedInUser::of($request), strtolower($prescription), $request->reason())->status]);
    }
}
