<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Auth\Contracts\ConsultAccessResolver;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Contracts\ServesConsult;
use App\Modules\Doctors\Support\ApprovedDoctor;

/**
 * RL-01 (a): a doctor opens the record of a person while a consult of the two is to come or runs, and until
 * `access.consult_window_days` after it was closed. The rule itself is the one of the booking (BookingAccess::doctorMayRead), asked for
 * every consult of the two; what the person hid stays hidden, because the policies ask PrivacyFilter besides.
 * serves() is the same question about one consult, for whatever the doctor writes after it.
 */
final class DoctorOfConsult implements ConsultAccessResolver, ServesConsult
{
    public function __construct(private readonly BookingAccess $bookings, private readonly ConsultFacts $consults) {}

    public function hasConsultWith(User $user, string $personId): bool
    {
        $doctorId = ApprovedDoctor::idOf($user);

        return $doctorId !== null && $this->bookings->doctorReadsPerson($doctorId, $personId);
    }

    public function serves(User $user, string $consultId): bool
    {
        $doctorId = ApprovedDoctor::idOf($user);
        $bookingId = $this->consults->byId($consultId)['bookingId'] ?? null;
        $booking = $doctorId === null || $bookingId === null ? null : Booking::query()->find($bookingId);

        return $doctorId !== null && $booking !== null && $this->bookings->doctorServes($doctorId, $booking);
    }
}
