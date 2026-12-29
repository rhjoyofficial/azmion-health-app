<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Notify\Contracts\StillTrue;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use Carbon\CarbonImmutable;

/**
 * Is an SMS about a basket still true when it leaves (plan-WP-15 decision 13)? What was paid or given back stays so. "We are checking" is
 * over as soon as the basket is bought: the payer has a notice about that.
 */
final class BasketStillSays implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        $status = Checkout::query()->whereKey($id)->value('status');

        return $status !== null && ($templateKey !== MoneyNotices::CHECKING || ! in_array($status, CheckoutStatus::BOUGHT, true));
    }
}
