<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Emergency;

use App\Core\Audit\AuditContext;
use App\Core\Http\ListQuery;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Models\User;
use App\Modules\DoctorPortal\Support\HistoryParts;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Foundation\Support\EmergencyWindow;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Prescriptions\Reads\EarlierPrescriptions;
use App\Modules\Vault\Support\PapersOfPatient;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The record of a patient behind an open emergency access, and only for reading (plan-WP-19 decision 22). The window is asked at every call,
 * every look stands in the access log with the id of the emergency, and what the patient hides is never read: no count and no sentence
 * says that something is missing (Default 1).
 */
final readonly class ReadInEmergency
{
    public function __construct(
        private EmergencyWindows $windows,
        private HistoryParts $parts,
        private EarlierPrescriptions $prescriptions,
        private PapersOfPatient $papers,
        private SwitchedOffPeople $people,
        private AuditContext $context,
    ) {}

    /** The own open window, or the 404 of an unknown id: also one second after its end. */
    public function window(User $doctor, string $accessId): EmergencyWindow
    {
        $window = Gate::forUser($doctor)->allows(WorkPermissions::EMERGENCY_OPEN) ? $this->windows->find($doctor, $accessId) : null;
        if ($window === null || $this->people->isOff($window->personId)) {
            throw new NotFoundHttpException;
        }
        $this->context->setActorRole($window->actorRole === 'duty_supervisor' ? 'SUP' : 'DUT');

        return $window;
    }

    /** @return array<string, mixed> */
    public function handle(User $doctor, string $accessId, ListQuery $list): array
    {
        $window = $this->opened($doctor, $accessId);

        return $this->parts->all($doctor, $window->personId, null, $list);
    }

    /**
     * The next rows of one list.
     *
     * @param  'prescriptions'|'notes'|'papers'  $part
     * @return array{data: list<array<string, mixed>>, nextCursor: string|null}
     */
    public function more(User $doctor, string $accessId, string $part, ListQuery $list): array
    {
        return $this->parts->list($part, $doctor, $this->opened($doctor, $accessId)->personId, null, $list);
    }

    /** @return array<string, mixed> one signed prescription; its own line in the access log */
    public function prescription(User $doctor, string $accessId, string $prescriptionId): array
    {
        $window = $this->window($doctor, $accessId);

        return $this->prescriptions->open($doctor, $window->personId, $prescriptionId, $window->id);
    }

    /** @return array<string, mixed> one paper of the record; its own line in the access log */
    public function paper(User $doctor, string $accessId, string $itemId): array
    {
        $window = $this->window($doctor, $accessId);

        return $this->papers->open($doctor, $window->personId, $itemId, $window->id);
    }

    private function opened(User $doctor, string $accessId): EmergencyWindow
    {
        $window = $this->window($doctor, $accessId);
        $this->windows->wasRead($window);

        return $window;
    }
}
