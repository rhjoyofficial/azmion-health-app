<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\NightPart;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Support\NightRuns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Every five minutes: baskets past their end let go of the wallet part and the dues they hold (plan-WP-13 decision 14). The net under
 * LetGoOfBookingBasketsJob, for what a dead worker left. It also starts a night again that stands
 * still, or that nobody started (42).
 */
final class SweepMoneyJob implements ShouldQueue
{
    use Queueable;

    private const int AT_ONCE = 200;

    /** Checks that failed are not tried every five minutes. */
    private const int SUMS_STAND_STILL_MINUTES = 60;

    public int $timeout = 55;

    public function handle(LetGoOfBasket $letGo, NightRuns $nights, Clock $clock): void
    {
        $now = $clock->now();
        $after = null;
        do {
            // Behind the last one, not from the front again: 200 baskets that fail every time would hold back all others.
            $over = Checkout::query()->whereIn('status', CheckoutStatus::LIVING)->where('expires_at', '<=', $now)
                ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit(self::AT_ONCE)->pluck('id')->all();
            foreach ($over as $checkoutId) {
                try {
                    $letGo->handle($checkoutId);
                } catch (Throwable $e) {
                    // One basket that fails does not keep the money of the others.
                    report($e);
                }
                $after = $checkoutId;
            }
        } while (count($over) === self::AT_ONCE);

        if ($nights->standsStill()) {
            NightlyCompareJob::dispatch();
        }
        if ($nights->standsStill(NightPart::OWN_SUMS, self::SUMS_STAND_STILL_MINUTES)) {
            NightlySumsJob::dispatch();
        }
    }
}
