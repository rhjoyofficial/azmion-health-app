<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Models\User;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * Does somebody of the office stand on a side of this consult (plan-WP-17 decisions 20 and 24)? Asked before the record is read, which
 * may hold what the family must not learn, and before a consult is closed for a doctor, which gives money back and is nobody's own word.
 * The sides are the doctor of the consult, the patient, whoever paid, and whoever manages or cares for one of them. The rule is the one of
 * the money (plan-WP-13 decision 44), by every login with the same phone number.
 */
final readonly class OwnSide
{
    public function __construct(private TwoPeople $people, private ConsultMoneyReader $money) {}

    public function isOwn(User $by, ConsultState $consult): bool
    {
        $doctorUserId = (string) DB::table('doctors')->where('id', $consult->doctorId)->value('user_id');

        return $this->people->isOwn($by, $doctorUserId, $consult->personId)
            || array_any($this->money->payersOf($consult->bookingId), fn (string $payerId): bool => $this->people->isOwn($by, $payerId));
    }
}
