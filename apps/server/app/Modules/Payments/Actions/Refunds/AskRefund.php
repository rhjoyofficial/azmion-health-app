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
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Please give me my money back" (plan-WP-13 decision 26): one row that waits for finance. It moves no money, counts in no cap and holds
 * back no doctor's money. The words may name an illness: they stand in the row alone, never in the audit log, a notice or an error.
 */
final class AskRefund
{
    public function __construct(private readonly Baskets $baskets, private readonly AuditLogger $audit, private readonly MoneyNotices $notices, private readonly TwoPeople $people) {}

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

    /**
     * A colleague writes down what the payer said on the phone. Never for the own side. While a request with other words is open their
     * words would be kept nowhere, so it says no.
     *
     * @throws NotFoundHttpException no such payment
     * @throws PaymentProblem own_money, nothing_to_give_back, asked_already (409)
     * @throws AuthorizationException
     */
    public function forPayer(User $colleague, string $checkoutId, string $reason): RefundRequest
    {
        // A patient holds the same right, for themselves.
        if ($colleague->account_kind !== 'staff') {
            throw new AuthorizationException;
        }
        Gate::forUser($colleague)->authorize('payments.refunds.request');
        $basket = Checkout::query()->findOr($checkoutId, static fn () => throw new NotFoundHttpException);
        $this->people->assertNotOwn($colleague, $basket->payer_user_id, $basket->person_id);

        $row = $this->write($colleague, $checkoutId, $reason);
        if ($row->asked_by !== $colleague->id || $row->reason !== $reason) {
            throw new PaymentProblem('asked_already');
        }

        return $row;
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
