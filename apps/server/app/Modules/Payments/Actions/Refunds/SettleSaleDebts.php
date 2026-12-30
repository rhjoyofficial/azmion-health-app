<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Ledger\OwnerBalances;
use App\Modules\Payments\Contracts\SaleDebts;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\PaidBasket;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\RefundParts;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A paid order at a partner has ended, and what is owed back becomes a refund by itself (plan-WP-22 decision 23). One order, one
 * transaction: the order first, then its basket, its payments and refunds, the entry, and the stamp. Called again it finds the stamp.
 *
 * It goes back in the shares it came in: from the partner's money and from our commission. When less of the partner's money lies with
 * us than its part, the patient still gets all of it and the rest is our goodwill; nobody's account goes below nothing.
 */
final class SettleSaleDebts
{
    private const int FULL_BP = 10000;

    public function __construct(private readonly SaleDebts $sales, private readonly Baskets $baskets, private readonly OwnerBalances $balances, private readonly OpenRefund $refund) {}

    /** @return bool this call settled it */
    public function handle(string $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $debt = $this->sales->lock($orderId);
            if ($debt === null) {
                return false;
            }
            $back = RefundParts::share($debt->priceTaka, $debt->refundBp, self::FULL_BP);
            if ($back === 0) {
                $this->sales->settled($orderId, 0);

                return true;
            }
            $ofPartner = RefundParts::share($debt->partnerTaka, $back, $debt->priceTaka);
            $basket = $this->basket($debt->checkoutId);
            $fromPartner = $ofPartner === 0 ? 0 : min($ofPartner, max(0, $this->balances->hold(Postings::PARTNER, $debt->partnerId)));
            $this->refund->forSale($debt, $basket, $back, $ofPartner, $fromPartner);
            $this->sales->settled($orderId, $fromPartner);

            return true;
        }, 3);
    }

    private function basket(string $checkoutId): PaidBasket
    {
        $basket = $this->baskets->lock([$checkoutId])->first() ?? throw new LogicException("basket {$checkoutId} of a sale is gone");
        $payment = $this->baskets->lockPayments([$checkoutId])->first(static fn (Payment $one): bool => $one->paid_at !== null && ! $one->late_after_hold);
        // Money of this basket that bought nothing goes back by itself, under its own payment.
        $given = $this->baskets->lockRefunds([$checkoutId])->filter(static fn (Refund $one): bool => in_array($one->status, RefundStatus::LIVE, true)
            && ($one->payment_id === null || $one->payment_id === $payment?->id));

        return new PaidBasket($basket->id, $basket->payer_user_id, $basket->money_paid_taka - $basket->refunded_taka, $payment?->id,
            $payment === null ? 0 : $payment->amount_taka - (int) $given->sum('from_payment_taka'));
    }
}
