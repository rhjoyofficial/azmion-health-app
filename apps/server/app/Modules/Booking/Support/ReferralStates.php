<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\Referral;

/**
 * Where a referral stands (plan-WP-12 decision 43): the one place that puts its status, its last day and its booking together. Whoever
 * writes asks under the lock of the person.
 */
final class ReferralStates
{
    public function __construct(private readonly Clock $clock) {}

    public function of(Referral $referral): ReferralState
    {
        return $this->ofMany([$referral])[$referral->id];
    }

    /**
     * @param  list<Referral>  $referrals
     * @return array<string, ReferralState> by referral id
     */
    public function ofMany(array $referrals): array
    {
        $ids = array_values(array_filter(array_map(fn (Referral $one): ?string => $one->booking_id, $referrals)));
        $bookings = $ids === [] ? [] : Booking::query()->whereIn('id', $ids)->pluck('status', 'id')->all();
        $now = $this->clock->now();
        $states = [];
        foreach ($referrals as $one) {
            $status = ReferralStatus::from($one->status);
            $isBooked = $one->booking_id !== null && BookingStatus::from($bookings[$one->booking_id])->isLive();
            $states[$one->id] = match (true) {
                $status === ReferralStatus::Declined => ReferralState::Declined,
                $status === ReferralStatus::Expired => ReferralState::Expired,
                $isBooked => ReferralState::Booked,
                $one->expires_at->lessThanOrEqualTo($now) => ReferralState::Expired,
                $status === ReferralStatus::Proposed => ReferralState::Waiting,
                default => ReferralState::Agreed,
            };
        }

        return $states;
    }
}
