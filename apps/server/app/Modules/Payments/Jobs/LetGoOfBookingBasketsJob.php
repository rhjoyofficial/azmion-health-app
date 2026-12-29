<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ends the baskets of a booking that is over (plan-WP-13 decision 14), after the transaction that ended it. LetGoOfBasket asks the booking
 * again, so a call too many does no harm; what this job misses the sweep finds.
 */
final class LetGoOfBookingBasketsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 55;

    public function __construct(public readonly string $bookingId) {}

    public function handle(LetGoOfBasket $letGo): void
    {
        $living = Checkout::query()->where('purpose_type', 'booking')->where('purpose_id', $this->bookingId)->whereIn('status', CheckoutStatus::LIVING)->orderBy('id')->pluck('id');
        foreach ($living as $checkoutId) {
            $letGo->handle($checkoutId);
        }
    }
}
