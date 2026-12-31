<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Models\User;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\DoctorPortal\Models\DoctorChat;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\DeskSeat;
use Illuminate\Support\Str;

/**
 * The patients of a shift (spec/03, scope of `foundation.emergency_access.open`): in a consult that is not over, in the line, behind a danger
 * alert that nobody has finished, in a chat that a doctor of the shift holds. Whoever is none of them has no emergency here.
 */
final readonly class EmergencyPlaces
{
    public function __construct(private ConsultStates $consults, private AlertDesk $alerts) {}

    /** The person of this place, when it belongs to the shift of this seat and is open. Null is the 404 of an unknown id. */
    public function personOf(User $user, DeskSeat $seat, EmergencyPlace $place, string $id): ?string
    {
        if ($seat->shiftId === null || ! Str::isUuid($id)) {
            return null;
        }
        if ($place === EmergencyPlace::Consult) {
            $consult = $this->consults->find($id);

            return $consult?->dutyShiftId === $seat->shiftId && in_array($consult->status, ConsultStatus::OPEN, true) ? $consult->personId : null;
        }

        return match ($place) {
            EmergencyPlace::QueueEntry => DutyPost::personInLine($id, $seat->shiftId),
            EmergencyPlace::CriticalAlert => $this->alerts->personOfOpen($seat, $id),
            EmergencyPlace::DoctorChat => DoctorChat::query()->whereKey($id)->where('claimed_shift_id', $seat->shiftId)->where('status', 'assigned')->first(['person_id'])?->person_id,
        };
    }
}
