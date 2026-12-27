<?php

declare(strict_types=1);

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Money goes back: the row stands and is booked. A part for the bank waits to be sent. Sent after the commit, with the id only. */
final readonly class RefundDecided
{
    use Dispatchable;

    public function __construct(public string $refundId) {}
}
