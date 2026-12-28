<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** Money that goes back to the card it came from, under a number of ours that is stored before the call and never changes. */
final readonly class RefundOrder
{
    public function __construct(public string $refundNo, public string $bankTranId, public int $amountTaka, public ?string $bankRef = null) {}
}
