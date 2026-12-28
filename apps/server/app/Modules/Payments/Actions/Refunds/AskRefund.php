<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Core\Notify\NotificationLink;
use App\Models\User;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\RefundRequest;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\MoneyNotices;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Please give me my money back" (plan-WP-13 decision 26): one row that waits for finance. It moves no money, counts in no cap and holds
 * back no doctor's money. The words may name an illness: they stand in the row alone, never in the audit log, a notice or an error.
 */
final class AskRefund
{
    public function __construct(private readonly Baskets $baskets, private readonly AuditLogger $audit, private readonly MoneyNotices $notices) {}

    /**
     * The login that paid asks. A second press gives the request that is open already.
     *
     * @throws NotFoundHttpException no such payment, or somebody else's
     * @throws PaymentProblem nothing_to_give_back (409)
     */
    public function byPayer(User $asker, string $checkoutId, string $reason): RefundRequest
    {
        if (! Checkout::query()->whereKey($checkoutId)->where('payer_user_id', $asker->id)->exists()) {
            throw new NotFoundHttpException;
        }

        return $this->write($asker, $checkoutId, $reason);
    }

    /** Whoever calls has asked whether $asker may. Row 9 of the lock order: two windows wait here for each other, so the second finds the row of the first. */
    private function write(User $asker, string $checkoutId, string $reason): RefundRequest
    {
        return DB::transaction(function () use ($asker, $checkoutId, $reason): RefundRequest {
            $basket = $this->baskets->lock([$checkoutId])->firstOrFail();
            $open = RefundRequest::query()->where('checkout_id', $checkoutId)->where('status', 'open')->first();
            if ($open !== null) {
                return $open;
            }
            if (! in_array($basket->status, CheckoutStatus::BOUGHT, true) || $basket->refunded_taka >= $basket->money_paid_taka) {
                throw new PaymentProblem('nothing_to_give_back');
            }
            $row = RefundRequest::query()->create(['checkout_id' => $checkoutId, 'asked_by' => $asker->id, 'for_user_id' => $basket->payer_user_id, 'reason' => $reason, 'status' => 'open']);
            $this->audit->audit('refund_request.asked', $row, after: ['checkout_id' => $checkoutId, 'for_user_id' => $basket->payer_user_id, 'status' => 'open']);
            DB::afterCommit(fn () => $this->notices->finance('payments.refunds.issue', MoneyNotices::FOR_FINANCE_REQUEST, new NotificationLink('refund_request', $row->id)));

            return $row;
        }, 3);
    }
}
