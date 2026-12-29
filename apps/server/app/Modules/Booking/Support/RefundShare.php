<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\Booking;
use InvalidArgumentException;

/** What is owed back of a paid booking: the share in basis points and why (plan-WP-12 decision 29). */
final readonly class RefundShare
{
    public const int ALL = 10000;

    public function __construct(public int $bp, public RefundReason $reason)
    {
        if ($bp < 0 || $bp > self::ALL) {
            throw new InvalidArgumentException('a share is 0 to 10000 basis points');
        }
    }

    /** For "you get back 500 of 500 taka": half a taka is rounded up, as WP-13 will pay it. */
    public function taka(Booking $booking): int
    {
        return self::takaOf($booking->fee_taka, $this->bp);
    }

    public static function takaOf(int $feeTaka, int $bp): int
    {
        return intdiv($feeTaka * $bp + intdiv(self::ALL, 2), self::ALL);
    }
}
