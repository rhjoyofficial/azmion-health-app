<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Enums\EarlierSays;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\GatewayOff;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\RefundQueue;
use App\Modules\Payments\Support\TranId;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Sends a refund to the bank, once (plan-WP-13 decision 24). First our number is stored, the row becomes `initiated`, and that is committed;
 * only then the bank is called, while no row is held. Whoever comes second finds the row `initiated` and does nothing.
 *
 * So a worker that dies, before or after the call, leaves a row that says "it may have been sent": from there on the bank is asked
 * (AskBankAboutRefund), never told again.
 *
 * A next try asks about the earlier ones first (AskBeforeItLeaves): it leaves only when the bank says no about each of them.
 */
final class SendRefund
{
    public function __construct(
        private readonly GatewayBinding $gateways,
        private readonly Baskets $baskets,
        private readonly RefundQueue $queue,
        private readonly RecordRefundAnswer $record,
        private readonly AskBeforeItLeaves $ask,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(string $refundId): void
    {
        $refund = Refund::query()->with('payment')->find($refundId);
        if ($refund === null || ! $this->queue->mayLeaveNow($refund) || $this->ask->look($refund) !== EarlierSays::Nothing) {
            return;
        }
        $sent = $this->claim($refundId);
        if ($sent === null) {
            return;
        }
        [$gateway, $order] = $sent;
        try {
            $answer = $this->gateways->for($gateway)->refund($order);
        } catch (GatewayFailed) {
            return; // It may or may not have been made. The row carries the time of our first question.
        }
        // Whatever it calls this answer, it means "taken" and no more: only a later question tells the end.
        $answer->state === 'refused' ? $this->record->refused($refundId) : $this->record->taken($refundId, $answer->bankRef);
    }

    /** @return array{0: string, 1: RefundOrder}|null the company, and what it is told; null: not to be sent now, or not any more */
    private function claim(string $refundId): ?array
    {
        return DB::transaction(function () use ($refundId): ?array {
            $basketId = Refund::query()->whereKey($refundId)->value('checkout_id');
            if (! is_string($basketId)) {
                return null;
            }
            $this->baskets->lock([$basketId]);
            $payments = $this->baskets->lockPayments([$basketId]);
            $refund = $this->baskets->lockRefunds([$basketId])->get($refundId);
            if ($refund === null || ! $this->queue->mayLeaveNow($refund)) {
                return null;
            }
            $payment = $payments->get((string) $refund->payment_id) ?? throw new LogicException("refund {$refund->id} has no payment to go back to");
            if ($this->gateways->for($payment->gateway) instanceof GatewayOff) {
                return null; // Nobody can be told. It stays approved and leaves when the company can be reached again.
            }
            $bankTranId = $payment->gateway_bank_tran_id ?? throw new LogicException("payment {$payment->id} has no number of the bank");
            $now = $this->clock->now();
            $refund->forceFill([
                'status' => RefundStatus::Initiated->value, 'gateway_refund_no' => TranId::next('R'), 'checks' => 0,
                'next_check_at' => $now->addHours(AskBankAboutRefund::FIRST_AFTER_HOURS),
                // How long it is on its way is counted from here (refunds.on_its_way_days).
                'rule_snapshot' => [...array_diff_key($refund->rule_snapshot, [RefundQueue::WAITS_FOR => true]), 'sent_at' => $now->toIso8601ZuluString()],
            ])->save();
            TellPanel::isOver($refund->id);
            $this->audit->audit('refund.initiated', $refund, ['status' => RefundStatus::Approved->value], ['status' => $refund->status, 'to_send_taka' => $refund->to_send_taka]);

            return [$payment->gateway, new RefundOrder((string) $refund->gateway_refund_no, $bankTranId, $refund->to_send_taka)];
        }, 3);
    }
}
