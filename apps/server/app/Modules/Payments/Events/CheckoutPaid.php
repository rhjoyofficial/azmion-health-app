<?php

declare(strict_types=1);

namespace App\Modules\Payments\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** A basket is bought. Sent after the commit, with the id only. */
final readonly class CheckoutPaid
{
    use Dispatchable;

    public function __construct(public string $checkoutId) {}
}
