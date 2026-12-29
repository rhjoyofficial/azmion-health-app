<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Prescriptions\Actions\CancelPrescription;
use App\Modules\Prescriptions\Actions\CloseForDoctor;
use App\Modules\Prescriptions\Actions\Office\ReadForOffice;
use App\Modules\Prescriptions\Http\Requests\ReasonRequest;
use App\Modules\Prescriptions\Http\Support\SignedInUser;
use App\Modules\Prescriptions\Http\Support\WordsJson;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Support\RxPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** What the office may do for a doctor who cannot (plan-WP-17 decisions 24 and 26): both ask for a fresh second step and a reason. */
final readonly class OfficePrescriptionController
{
    /** The right to read also belongs to who helps in a consult; the office's door is for these two alone (spec/03, "SUP and ML R"). */
    private const array READERS = ['SUP', 'ML'];

    public function __construct(private PermissionSet $permissions) {}

    /** The page shows the number and asks for the reason. The words come only with the reason, in the answer to `read`. */
    public function show(Request $request, string $prescription): Response
    {
        $this->assertReader($request);
        $row = Prescription::query()->findOrFail(strtolower($prescription));
        abort_if($row->status === 'draft', 404);

        return Inertia::render('admin/prescriptions/show', [
            'number' => $row->number,
            'reasonMinChars' => app(SettingsService::class)->int('rx.amend_reason_min_chars'),
            'actions' => [
                'read' => PublicUrl::to("/admin/prescriptions/{$row->id}/read"),
                'cancel' => Gate::forUser(SignedInUser::of($request))->allows(RxPermissions::CANCEL) && $row->status !== 'cancelled'
                    ? PublicUrl::to("/admin/prescriptions/{$row->id}/cancel") : null,
            ],
        ]);
    }

    /** In the body and not in the address: a reason in an address stands in the log of every web server on the way. */
    public function read(ReasonRequest $request, string $prescription, ReadForOffice $read): JsonResponse
    {
        $this->assertReader($request);

        return new JsonResponse(['versions' => array_map(static fn (array $one): array => [
            'status' => $one['version']->status,
            'signedAt' => $one['version']->signed_at?->toIso8601ZuluString(),
            'changeReason' => $one['version']->amend_reason,
            'cancelledAt' => $one['version']->cancelled_at?->toIso8601ZuluString(),
            'cancelReason' => $one['version']->cancel_reason,
            'words' => WordsJson::of($one['patient']),
            'record' => ['facts' => $one['record']->facts, 'answers' => $one['record']->answers, 'warnings' => $one['record']->warnings],
        ], $read->handle(strtolower($prescription), $request->reason()))]);
    }

    private function assertReader(Request $request): void
    {
        abort_if(array_intersect(self::READERS, $this->permissions->rolesFor(SignedInUser::of($request))) === [], 403);
    }

    public function closeForDoctor(ReasonRequest $request, string $consult, CloseForDoctor $close): JsonResponse
    {
        return new JsonResponse(['status' => $close->handle(SignedInUser::of($request), strtolower($consult), $request->reason())->status]);
    }

    public function cancel(ReasonRequest $request, string $prescription, CancelPrescription $cancel): JsonResponse
    {
        return new JsonResponse(['status' => $cancel->byOffice(SignedInUser::of($request), strtolower($prescription), $request->reason())->status]);
    }
}
