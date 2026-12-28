<?php

declare(strict_types=1);

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A payment is held: a person of finance must look at it. Sent after the commit, with the id only. */
final readonly class MoneyNeedsYou
{
    use Dispatchable;

    public function __construct(public string $paymentId) {}
}
