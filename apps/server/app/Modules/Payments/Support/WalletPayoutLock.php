<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\WalletPayout;

/**
 * Holds one payout that goes to a card, in the lock order of plan-WP-13: the basket of its payment (9), its payments (11), its refunds and
 * then the payout (12). The database counts the payouts of a payment against what it gave to the wallet, so the basket is held as well.
 */
final class WalletPayoutLock
{
    public function __construct(private readonly Baskets $baskets) {}

    /** @return array{0: WalletPayout, 1: Payment|null}|null null: there is no such row. The payment is null when it goes to an account. */
    public function take(string $payoutId): ?array
    {
        $paymentId = WalletPayout::query()->whereKey($payoutId)->value('payment_id');
        $payment = null;
        if (is_string($paymentId)) {
            $basketId = (string) Payment::query()->whereKey($paymentId)->value('checkout_id');
            $this->baskets->lock([$basketId]);
            $payment = $this->baskets->lockPayments([$basketId])->get($paymentId);
            $this->baskets->lockRefunds([$basketId]);
        }
        $row = WalletPayout::query()->whereKey($payoutId)->lockForUpdate()->first();

        return $row === null ? null : [$row, $payment];
    }
}
