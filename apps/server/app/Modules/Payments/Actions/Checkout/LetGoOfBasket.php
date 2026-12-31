<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\PaymentState;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Support\Facades\DB;

/**
 * Gives back what a basket holds while its attempt runs (plan-WP-13 decisions 8 and 14): the wallet part (P4), the coupon
 * and the tokens, and the dues it asks for.
 *
 * - release(): the attempt ended. The basket is open again and the patient may try once more. Used by StartPayment and SettlePayment in
 *   their own transaction, under their locks.
 * - handle(): what the basket is for is over (the kept time ran out, or it was cancelled before it was paid). The basket ends. It runs
 *   after the transaction of the booking, or minutes later from the sweep; twice does no harm.
 *
 * The bank has no way to end its page, so money may still come for a basket that was let go: SettlePayment decides about it.
 */
final class LetGoOfBasket
{
    public function __construct(
        private readonly Baskets $baskets,
        private readonly Purposes $purposes,
        private readonly Discounts $discounts,
        private readonly Postings $postings,
        private readonly PaymentState $state,
        private readonly Clock $clock,
    ) {}

    /** @return bool this call ended the basket */
    public function handle(string $checkoutId): bool
    {
        return DB::transaction(function () use ($checkoutId): bool {
            $basket = $this->baskets->lock([$checkoutId])->first();
            $this->discounts->lock([$checkoutId]);

            return $basket !== null && $this->endIfOver($basket);
        }, 3);
    }

    /** The same for a basket that the caller has locked: StartPayment does not wait for the sweep. */
    public function endIfOver(Checkout $basket): bool
    {
        if (! in_array($basket->status, CheckoutStatus::LIVING, true)) {
            return false;
        }
        $timeIsOver = $basket->expires_at->lessThanOrEqualTo($this->clock->now());
        if (! $timeIsOver && $this->purposes->of($basket->purpose_type)->facts($basket->purpose_id)->wanted) {
            return false;
        }
        $this->end($basket);

        return true;
    }

    /** Ends a living basket that is locked: its attempt, if one runs, and the basket. */
    public function end(Checkout $basket): void
    {
        $attempt = $this->baskets->lockPayments([$basket->id])->first(static fn (Payment $payment): bool => in_array($payment->status, PaymentStatus::ATTEMPT, true));
        if ($attempt !== null) {
            $this->state->change($attempt, PaymentStatus::Expired);
            $this->release($basket, $attempt);
        }
        $basket->forceFill(['status' => CheckoutStatus::Expired->value])->save();
    }

    /**
     * The attempt that held the wallet part and the dues has ended. Call it once per attempt: only the open attempt of a basket holds
     * anything, and P4 has the attempt as its source.
     */
    public function release(Checkout $basket, Payment $attempt): void
    {
        $this->discounts->letGo($basket->id);
        if ($basket->wallet_used_taka > 0) {
            $this->postings->walletReleased($attempt->id, $basket->payer_user_id, $basket->wallet_used_taka);
        }
        PatientDue::query()->where('in_checkout_id', $basket->id)->orderBy('id')->get()
            ->each(static fn (PatientDue $due) => $due->forceFill(['in_checkout_id' => null])->save());
        $basket->forceFill(['status' => CheckoutStatus::Open->value])->save();
    }
}
