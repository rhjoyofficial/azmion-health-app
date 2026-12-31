<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\History;

use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Booking\Actions\Console\ShowDoctorBooking;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\HistoryParts;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\Prescriptions\Reads\EarlierPrescriptions;
use App\Modules\Vault\Support\PapersOfPatient;

/**
 * The one reader of the history of a patient (plan-WP-19 decisions 6 to 8, FR-DPT-02). The right is asked by the consult at every call,
 * every opening writes its line in the access log before the answer leaves, and what the person hides from this doctor is never read:
 * no count and no sentence says that something is missing.
 */
final readonly class ReadPatientHistory
{
    public function __construct(
        private WorkAccess $access,
        private ConsultStates $consults,
        private HistoryParts $parts,
        private ShowDoctorBooking $booking,
        private EarlierPrescriptions $prescriptions,
        private PapersOfPatient $papers,
    ) {}

    /** @return array<string, mixed> WorkHistory */
    public function handle(User $doctor, string $consultId, ListQuery $list): array
    {
        $consult = $this->opened($doctor, $consultId);

        return ['form' => $this->booking->formOf($consult->bookingId), ...$this->parts->all($doctor, $consult->personId, $consult->id, $list)];
    }

    /**
     * The next rows of one list.
     *
     * @param  'prescriptions'|'notes'|'papers'  $part
     * @return array{data: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function more(User $doctor, string $consultId, string $part, ListQuery $list): array
    {
        $consult = $this->opened($doctor, $consultId);

        return $this->parts->list($part, $doctor, $consult->personId, $consult->id, $list);
    }

    /** @return array<string, mixed> one signed prescription; its own line in the access log */
    public function prescription(User $doctor, string $consultId, string $prescriptionId): array
    {
        return $this->prescriptions->open($doctor, $this->access->record($doctor, $consultId)->personId, $prescriptionId);
    }

    /** @return array<string, mixed> one paper of the record; its own line in the access log */
    public function paper(User $doctor, string $consultId, string $itemId): array
    {
        return $this->papers->open($doctor, $this->access->record($doctor, $consultId)->personId, $itemId);
    }

    private function opened(User $doctor, string $consultId): ConsultState
    {
        $consult = $this->access->record($doctor, $consultId);
        $this->consults->wasRead($consult->id);

        return $consult;
    }
}
