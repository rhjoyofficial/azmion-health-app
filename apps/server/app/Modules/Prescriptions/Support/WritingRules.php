<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Calls\Support\ConsultState;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;

/** May this consult take a prescription now, and which row is written (plan-WP-17 decision 1 and the route table)? */
final class WritingRules
{
    public function __construct(private readonly RxAccess $access) {}

    /** The one prescription of the consult that counts, or null: a cancelled one does not. */
    public function living(string $consultId): ?Prescription
    {
        return Prescription::query()->where('consult_id', $consultId)->where('status', '<>', 'cancelled')->first();
    }

    public function draftOf(Prescription $prescription): ?PrescriptionVersion
    {
        return PrescriptionVersion::query()->where('prescription_id', $prescription->id)->where('status', 'draft')->first();
    }

    /**
     * Why nothing can be written, or null.
     *
     * @return 'too_late'|'money_goes_back'|'closed_without_care'|'signed'|null
     */
    public function refusal(ConsultState $consult, ?Prescription $living): ?string
    {
        $isChange = $living !== null && $living->current_version_id !== null && $living->status !== 'draft';

        return match (true) {
            $isChange => $this->draftOf($living) === null ? 'signed' : ($this->access->isInsideWindow($consult) ? null : 'too_late'),
            $consult->status !== 'closed' => null,
            $consult->closeKind === 'unable_to_complete' => 'closed_without_care',
            $consult->closeKind !== 'signed' && $consult->serviceOutcome === 'not_enough' => 'money_goes_back',
            default => $this->access->isInsideWindow($consult) ? null : 'too_late',
        };
    }

    /** @throws RxProblem */
    public function assertMayWrite(ConsultState $consult, ?Prescription $living): void
    {
        $why = $this->refusal($consult, $living);
        if ($why !== null) {
            throw new RxProblem($why);
        }
    }
}
