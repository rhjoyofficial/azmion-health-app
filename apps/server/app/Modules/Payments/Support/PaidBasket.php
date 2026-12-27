<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** One basket in which something was paid for a booking: its own, or one in which a due of it was paid. */
final readonly class PaidBasket
{
    /**
     * @param  int  $roomTaka  paid in it for this booking, without what went back already
     * @param  string|null  $paymentId  the bank's payment of the basket; null: the wallet paid all
     * @param  int  $cardLeftTaka  what of that payment has not gone back yet
     */
    public function __construct(public string $checkoutId, public string $payerId, public int $roomTaka, public ?string $paymentId, public int $cardLeftTaka) {}
}
