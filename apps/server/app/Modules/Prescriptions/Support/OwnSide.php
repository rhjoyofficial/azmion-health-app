<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\TwoPeople;

/**
 * Does somebody of the office stand on a side of this consult (plan-WP-17 decisions 20 and 24)? Asked before the record is read, which
 * may hold what the family must not learn, and before a consult is closed for a doctor, which gives money back and is nobody's own word.
 * The sides are the doctor of the consult, the patient, whoever paid, and whoever manages or cares for one of them. The rule is the one of
 * the money (plan-WP-13 decision 44), by every login with the same phone number.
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
