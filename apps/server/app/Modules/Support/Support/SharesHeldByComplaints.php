<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Modules\Payments\Contracts\EarningHolds;

/** Our answer to Payments: the share of a visit waits while a complaint about it is open (plan-WP-13 decision 37, plan-WP-15 decision 28). */
final readonly class SharesHeldByComplaints implements EarningHolds
{
    public function __construct(private OpenComplaints $complaints) {}

    public function of(string $bookingId): bool
    {
        return $this->complaints->holdsShareOf($bookingId);
    }
}
