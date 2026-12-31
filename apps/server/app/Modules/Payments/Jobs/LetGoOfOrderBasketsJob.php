<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Ends the open baskets of an order at a partner that is over, as LetGoOfBookingBasketsJob does for a booking. What it misses the sweep finds. */
final class LetGoOfOrderBasketsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function __construct(public readonly string $orderId) {}

    public function handle(LetGoOfBasket $letGo): void
    {
        $living = Checkout::query()->where('purpose_type', 'service_order')->where('purpose_id', $this->orderId)->whereIn('status', CheckoutStatus::LIVING)->orderBy('id')->pluck('id');
        foreach ($living as $checkoutId) {
            $letGo->handle($checkoutId);
        }
    }
}
