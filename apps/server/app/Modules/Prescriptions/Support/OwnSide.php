<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\TwoPeople;

/**
 * Does whoever closes a consult for a doctor stand on a side of it (plan-WP-17 decision 24)? Closing gives money back, so it is nobody's
 * own word: not of the doctor of the consult, not of the patient, not of whoever paid, and not of somebody who cares for one of them. The
 * rule about sides is the one of the money (plan-WP-13 decision 44), by every login with the same phone number.
 */
final readonly class OwnSide
{
    public function __construct(private TwoPeople $people, private ConsultMoneyReader $money) {}

    public function isOwn(User $by, Consult $consult): bool
    {
        $doctorUserId = Doctor::query()->whereKey($consult->doctor_id)->valueOrFail('user_id');

        return $this->people->isOwn($by, $doctorUserId, $consult->person_id)
            || array_any($this->money->payersOf($consult->booking_id), fn (string $payerId): bool => $this->people->isOwn($by, $payerId));
    }
}
