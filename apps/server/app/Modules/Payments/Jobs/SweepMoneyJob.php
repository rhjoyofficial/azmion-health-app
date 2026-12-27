<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every five minutes: baskets past their end let go of the wallet part and the dues they hold (plan-WP-13 decision 14). Nobody tells us
 * when a kept time runs out, so this is how such a basket ends when the patient does not come back; who does come back ends it with the
 * first tap (StartPayment). Later pieces add what else a dead worker may leave: refunds that were not sent (13a), a night that stopped.
 */
final class SweepMoneyJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    public int $timeout = 55;

    public function handle(LetGoOfBasket $letGo, Clock $clock): void
    {
        $over = Checkout::query()->whereIn('status', CheckoutStatus::LIVING)->where('expires_at', '<=', $clock->now())
            ->orderBy('expires_at')->limit(self::AT_ONCE)->pluck('id');
        foreach ($over as $checkoutId) {
            try {
                $letGo->handle($checkoutId);
            } catch (Throwable $e) {
                // One basket that fails does not keep the money of the others.
                report($e);
            }
        }
    }
}
