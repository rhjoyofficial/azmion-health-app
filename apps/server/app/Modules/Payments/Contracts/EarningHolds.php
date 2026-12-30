<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * Must the doctor's share of this consult wait? (plan-WP-13 decision 37). WP-15 binds it: yes from the day somebody complains about the
 * consult until our answer is out. The doctor is never told which consult waits, nor why: it would name the one who complained.
 */
interface EarningHolds
{
    public function of(string $bookingId): bool;
}
