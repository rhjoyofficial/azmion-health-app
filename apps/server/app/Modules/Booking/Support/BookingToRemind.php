<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;

/** What a reminder of a booking says, and to whom. No health word and no price is in it. */
final readonly class BookingToRemind
{
    /** @param  list<User>  $users  the patient's side, without anybody the consult is hidden from */
    public function __construct(
        public BookingMoment $moment,
        public string $personId,
        /** In the last hours before the start nothing comes back (CR-36), as the patient was shown. Null: the booking does not say. */
        public ?int $lastHours,
        public string $doctor,
        public array $users,
        /** The one login that gets the SMS; null: nobody. */
        public ?string $texted,
    ) {}
}
