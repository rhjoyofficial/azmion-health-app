<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Emergency;

use App\Models\User;
use App\Modules\DoctorPortal\Support\EmergencyPlace;
use App\Modules\DoctorPortal\Support\EmergencyPlaces;
use App\Modules\DoctorPortal\Support\WorkPermissions;
use App\Modules\Foundation\Support\EmergencyWindows;
use App\Modules\Vault\Support\DutyRoster;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The page that asks for the reason: only for whoever could open an emergency access here (plan-WP-19 decision 22). It opens nothing. */
final readonly class AskEmergencyAccess
{
    public function __construct(private DutyRoster $roster, private EmergencyPlaces $places, private EmergencyWindows $windows) {}

    /** @return string|null the access of this doctor on this patient that is open already */
    public function handle(User $user, EmergencyPlace $place, string $placeId): ?string
    {
        $seat = Gate::forUser($user)->allows(WorkPermissions::EMERGENCY_OPEN) ? $this->roster->seatOf($user) : null;
        $personId = $seat === null ? null : $this->places->personOf($user, $seat, $place, $placeId);

        return $personId === null ? throw new NotFoundHttpException : $this->windows->on($user, $personId)?->id;
    }
}
