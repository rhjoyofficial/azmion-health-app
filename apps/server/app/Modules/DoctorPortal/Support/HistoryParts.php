<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\PatientProfile;
use App\Modules\Prescriptions\Reads\EarlierPrescriptions;
use App\Modules\Vault\Support\PapersOfPatient;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The parts of the history of a patient, for the two doors to it: the consult (ReadPatientHistory) and the emergency (ReadInEmergency). It
 * asks for no right and writes no log: the door has done the first and does the second.
 */
final readonly class HistoryParts
{
    /** Rows of a list at once. */
    private const int ROWS = 20;

    public function __construct(
        private PatientProfile $profiles,
        private EarlierPrescriptions $prescriptions,
        private OlderNotes $notes,
        private PapersOfPatient $papers,
    ) {}

    /** @return array<string, mixed> everything but the form of a booking */
    public function all(User $doctor, string $personId, ?string $exceptConsultId, ListQuery $list): array
    {
        return [
            'profile' => $this->profiles->of($personId) ?? throw new NotFoundHttpException,
            'running' => $this->prescriptions->running($doctor, $personId),
            'prescriptions' => $this->list('prescriptions', $doctor, $personId, $exceptConsultId, $list),
            'notes' => $this->list('notes', $doctor, $personId, $exceptConsultId, $list),
            'papers' => $this->list('papers', $doctor, $personId, $exceptConsultId, $list),
        ];
    }

    /**
     * @param  'prescriptions'|'notes'|'papers'  $part
     * @return array{data: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function list(string $part, User $doctor, string $personId, ?string $exceptConsultId, ListQuery $list): array
    {
        $list = $list->defaultLimit(self::ROWS);
        /** @var Paginated<array<string, mixed>> $page */
        $page = match ($part) {
            'prescriptions' => $this->prescriptions->page($doctor, $personId, $list),
            'notes' => $this->notes->page($doctor, $personId, $exceptConsultId, $list),
            'papers' => $this->papers->page($doctor, $personId, $list),
        };
        $next = $page->meta['next_cursor'];

        return ['data' => $page->data, 'nextCursor' => is_string($next) ? $next : null];
    }
}
