<?php

declare(strict_types=1);

namespace App\Modules\Services\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** An order at a partner is over without a delivery, after the commit: whoever holds money for it lets go or gives it back. */
final class OrderEnded
{
    use Dispatchable;

    public function __construct(public readonly string $orderId) {}
}
