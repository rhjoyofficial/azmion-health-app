<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Prescriptions\Models\Prescription;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whose consult and whose prescription is it, for a doctor (plan-WP-17, routes)? The keys say what a role may do at all, this says with
 * which row. Every no is a 404. The doctor is asked at every call, so a suspended one sees nothing on the next request.
 */
final class RxAccess
{
    /** A call that has not begun has nothing to write; one that was cancelled never will. */
    private const array BEGUN = ['in_progress', 'interrupted', 'ended', 'closed'];

    public function __construct(private readonly ConsultStates $consults, private readonly SettingsService $settings, private readonly Clock $clock) {}

    /** The own consult, while the doctor may read this patient (`access.consult_window_days`). */
    public function ownConsult(User $doctor, string $consultId): ConsultState
    {
        $doctorId = ApprovedDoctor::idOf($doctor);
        $consult = $doctorId === null ? null : $this->consults->find($consultId);
        if ($consult === null || $consult->doctorId !== $doctorId || ! in_array($consult->status, self::BEGUN, true) || ! $this->isInsideWindow($consult)) {
            throw new NotFoundHttpException;
        }

        return $consult;
    }

    /** An own prescription, also after the window: stopping something dangerous is always allowed to the one who signed it (decision 21). */
    public function ownPrescription(User $doctor, string $prescriptionId): Prescription
    {
        $doctorId = ApprovedDoctor::idOf($doctor);
        $prescription = $doctorId !== null && Str::isUuid($prescriptionId)
            ? Prescription::query()->whereKey($prescriptionId)->where('doctor_id', $doctorId)->first() : null;

        return $prescription ?? throw new NotFoundHttpException;
    }

    /** The signed paper of an own consult whose days of reading are over: the only thing of it the doctor still sees. */
    public function paperAfterTheDays(User $doctor, string $consultId): ?string
    {
        $doctorId = ApprovedDoctor::idOf($doctor);
        $consult = $doctorId === null ? null : $this->consults->find($consultId);
        if ($consult === null || $consult->doctorId !== $doctorId || $this->isInsideWindow($consult)) {
            return null;
        }

        return Prescription::query()->where('consult_id', $consult->id)->where('status', '<>', 'draft')->orderByDesc('created_at')->orderByDesc('id')->value('id');
    }

    public function isInsideWindow(ConsultState $consult): bool
    {
        $from = $consult->closedAt ?? $consult->endedAt;

        return $from === null || $this->clock->now()->lessThanOrEqualTo($from->addDays($this->settings->int('access.consult_window_days')));
    }
}
