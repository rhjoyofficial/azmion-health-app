<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\History;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\PatientProfile;
use App\Modules\Booking\Actions\Console\ShowDoctorBooking;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Support\OlderNotes;
use App\Modules\DoctorPortal\Support\WorkAccess;
use App\Modules\Prescriptions\Reads\EarlierPrescriptions;
use App\Modules\Vault\Support\PapersOfPatient;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one reader of the history of a patient (plan-WP-19 decisions 6 to 8, FR-DPT-02). The right is asked by the consult at every call,
 * every opening writes its line in the access log before the answer leaves, and what the person hides from this doctor is never read:
 * no count and no sentence says that something is missing.
 */
final readonly class ReadPatientHistory
{
    /** Rows of a list at once. */
    private const int ROWS = 20;

    public function __construct(
        private WorkAccess $access,
        private ConsultStates $consults,
        private PatientProfile $profiles,
        private ShowDoctorBooking $booking,
        private EarlierPrescriptions $prescriptions,
        private OlderNotes $notes,
        private PapersOfPatient $papers,
    ) {}

    /** @return array<string, mixed> WorkHistory */
    public function handle(User $doctor, string $consultId, ListQuery $list): array
    {
        $consult = $this->opened($doctor, $consultId);

        return [
            'profile' => $this->profiles->of($consult->personId) ?? throw new NotFoundHttpException,
            'form' => $this->booking->formOf($consult->bookingId),
            'running' => $this->prescriptions->running($doctor, $consult->personId),
            'prescriptions' => $this->list('prescriptions', $doctor, $consult, $list),
            'notes' => $this->list('notes', $doctor, $consult, $list),
            'papers' => $this->list('papers', $doctor, $consult, $list),
        ];
    }

    /**
     * The next rows of one list.
     *
     * @param  'prescriptions'|'notes'|'papers'  $part
     * @return array{data: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function more(User $doctor, string $consultId, string $part, ListQuery $list): array
    {
        return $this->list($part, $doctor, $this->opened($doctor, $consultId), $list);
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

    /**
     * @param  'prescriptions'|'notes'|'papers'  $part
     * @return array{data: list<array<string, mixed>>, nextCursor: string|null}
     */
    private function list(string $part, User $doctor, ConsultState $consult, ListQuery $list): array
    {
        $list = $list->defaultLimit(self::ROWS);
        /** @var Paginated<array<string, mixed>> $page */
        $page = match ($part) {
            'prescriptions' => $this->prescriptions->page($doctor, $consult->personId, $list),
            'notes' => $this->notes->page($doctor, $consult->personId, $consult->id, $list),
            'papers' => $this->papers->page($doctor, $consult->personId, $list),
        };
        $next = $page->meta['next_cursor'];

        return ['data' => $page->data, 'nextCursor' => is_string($next) ? $next : null];
    }
}
