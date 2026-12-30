<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\DoctorPayee;

/** Why the account of a doctor who has left cannot be changed now, for the page and for the press. */
final readonly class LeftAccountChecks
{
    public function __construct(private Clock $clock) {}

    /**
     * @param  list<string>  $logins  every login of the person who asks or agrees (TwoPeople::loginIdsOf)
     * @param  bool  $isStopped  number and second step were both changed, and finance has not spoken to the doctor yet
     * @param  int  $waitHours  PayoutChecks::waitHours()
     * @return string|null a word of `payment_errors`; null: nothing stands in the way
     */
    public function problem(DoctorPayee $doctor, array $logins, bool $isStopped, int $waitHours): ?string
    {
        return match (true) {
            self::recovered($doctor, $logins) => 'hold_own_recovery',
            $isStopped => 'payout_on_hold',
            // The doctor was told at the number of before that it was moved. An account changed now would be told only to the new one.
            $doctor->phoneMovedAt !== null && $doctor->phoneMovedAt->addHours($waitHours)->greaterThan($this->clock->now()) => 'left_account_phone_new',
            default => null,
        };
    }

    /**
     * Whoever moved the number of this doctor or reset the second step has no hand in the account either, not even after the payouts go on again.
     *
     * @param  list<string>  $logins
     */
    public static function recovered(DoctorPayee $doctor, array $logins): bool
    {
        return array_intersect($doctor->recoveredBy, $logins) !== [];
    }
}
