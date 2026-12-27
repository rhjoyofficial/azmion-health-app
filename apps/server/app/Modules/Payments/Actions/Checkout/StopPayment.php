<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Stop that payment and pay here" (plan-WP-13, decision N11 of the lead): the attempt of this basket ends on our side, as with a new
 * tap (decision 6), and lets go of the wallet part and the dues. The basket lives on and may be paid while its time runs.
 *
 * The bank has no way to end its page. If it takes the money all the same, SettlePayment decides about it (S5 to S8).
 */
final class StopPayment
{
    public function __construct(private readonly Purposes $purposes, private readonly Baskets $baskets, private readonly LetGoOfBasket $letGo, private readonly AuditLogger $audit) {}

    /**
     * @return bool this call stopped an attempt; false: none was running any more
     *
     * @throws NotFoundHttpException no such basket, or this login may not pay for it
     */
    public function handle(User $user, string $checkoutId): bool
    {
        return DB::transaction(function () use ($user, $checkoutId): bool {
            $seen = Checkout::query()->find($checkoutId, ['id', 'purpose_type', 'purpose_id']) ?? throw new NotFoundHttpException;
            $purpose = $this->purposes->of($seen->purpose_type);
            if (! $purpose->mayPay($user, $seen->purpose_id)) {
                throw new NotFoundHttpException;
            }
            $purpose->lock($seen->purpose_id, $user);
            $basket = $this->baskets->lock([$checkoutId])->firstOrFail();
            $attempt = $this->baskets->lockPayments([$checkoutId])->first(static fn (Payment $payment): bool => in_array($payment->status, PaymentStatus::ATTEMPT, true));
            if ($basket->status !== CheckoutStatus::AwaitingPayment->value || $attempt === null) {
                return false;
            }
            $before = $attempt->status;
            $attempt->forceFill(['status' => PaymentStatus::Cancelled->value, 'page_address_enc' => null])->save();
            $this->letGo->release($basket, $attempt);
            $this->audit->audit('payment.cancelled', $attempt, ['status' => $before], ['status' => $attempt->status, 'checkout_id' => $basket->id]);

            return true;
        }, 3);
    }
}
