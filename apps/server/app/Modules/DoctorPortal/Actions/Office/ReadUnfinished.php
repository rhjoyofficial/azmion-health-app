<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Office;

use App\Models\User;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Prescriptions\Reads\UnsignedPrescriptions;
use App\Modules\Prescriptions\Support\OwnSide;
use App\Modules\Prescriptions\Support\RxPermissions;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;

/**
 * The consults a supervisor may end for a doctor who does not finish them (plan-WP-17 decision 24): the call is over and too long nobody
 * has closed it. Which doctor and since when, and no patient. One of the own side is not there at all: CloseForDoctor would refuse it, and
 * a line without a button would tell a supervisor that somebody of the family saw a doctor.
 */
final readonly class ReadUnfinished
{
    /** A technical end: the oldest first, the next ones come when these are done. */
    private const int ROWS = 30;

    public function __construct(
        private PermissionSet $permissions,
        private UnsignedPrescriptions $unsigned,
        private ConsultStates $consults,
        private OwnSide $sides,
        private BookedWith $doctors,
    ) {}

    /** @return list<array{doctorName: string|null, endedAt: string, closeUrl: string}> WorkUnfinishedRow */
    public function handle(User $by): array
    {
        Gate::forUser($by)->authorize(RxPermissions::CLOSE_FOR_DOCTOR);
        // The same question as at the door itself (OfficePrescriptionController::assertOffice).
        if (! in_array('SUP', $this->permissions->rolesFor($by), true) || ApprovedDoctor::idOf($by) === null) {
            throw new AuthorizationException;
        }
        $rows = $this->unsigned->forOffice()->limit(self::ROWS)->get(['id', 'doctor_id', 'ended_at'])
            ->reject(fn (object $row): bool => $this->sides->isOwn($by, $this->consults->get($row->id)));
        $names = $this->doctors->doctors(array_values($rows->pluck('doctor_id')->unique()->all()));

        return array_values($rows->map(static fn (object $row): array => [
            'doctorName' => $names[$row->doctor_id]['name'] ?? null,
            'endedAt' => CarbonImmutable::parse($row->ended_at)->utc()->toIso8601ZuluString(),
            'closeUrl' => "/console/office/consults/{$row->id}/close-for-doctor",
        ])->all());
    }
}
