<?php

declare(strict_types=1);

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** The money of a refund has arrived. Sent after the commit, with the id only. */
final readonly class RefundDone
{
    use Dispatchable;

    public function __construct(public string $refundId) {}
}
