<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Enums\EarlierSays;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\EarlierNumbers;

/**
 * Asks the bank what became of a refund that was sent (plan-WP-13 decision 24): six hours after it left, then every day, until the bank
 * gives a clear word or two people have looked into its panel. When this number came to nothing, or the bank never gave it one of its own,
 * the earlier numbers of the same money are asked too (EarlierNumbers). No row is held while it is asked.
 */
final class AskBankAboutRefund
{
    public const int FIRST_AFTER_HOURS = 6;

    public function __construct(private readonly GatewayBinding $gateways, private readonly RecordRefundAnswer $record, private readonly EarlierNumbers $earlier) {}

    public function handle(string $refundId): void
    {
        $refund = Refund::query()->with('payment')->find($refundId);
        if ($refund?->payment === null || $refund->status !== RefundStatus::Initiated->value) {
            return;
        }
        $order = new RefundOrder((string) $refund->gateway_refund_no, (string) $refund->payment->gateway_bank_tran_id, $refund->to_send_taka, $refund->gateway_refund_ref);
        try {
            $answer = $this->gateways->for($refund->payment->gateway)->refundState($order);
        } catch (GatewayFailed $e) {
            // Cancelled: the bank does not say whether the patient has the money.
            $isCancelled = $e->isCancelledRefund();
            $before = $isCancelled || $refund->gateway_refund_ref === null ? $this->earlier->ask($refund) : null;
            $before?->says === EarlierSays::Arrived ? $this->record->arrivedEarlier($refundId, (string) $before->bankRef) : $this->record->notDecided($refundId, isCancelled: $isCancelled);

            return;
        }
        match ($answer->state) {
            'done' => $this->record->arrived($refundId, bankRef: $answer->bankRef),
            'refused' => $this->refused($refund),
            // On its way, so it is not ended by an earlier one: that would hide money that goes twice.
            'processing' => $this->record->notDecided($refundId, $answer->bankRef),
        };
    }

    /** Before another try begins: did one of the earlier ones arrive, or is it on its way? */
    private function refused(Refund $refund): void
    {
        $before = $this->earlier->ask($refund);
        match ($before->says) {
            EarlierSays::Arrived => $this->record->arrivedEarlier($refund->id, (string) $before->bankRef),
            EarlierSays::OnItsWay => $this->record->notDecided($refund->id),
            // This one came to nothing for sure. Its follower asks about the earlier ones again before it leaves (AskBeforeItLeaves).
            EarlierSays::Unknown, EarlierSays::Nothing => $this->record->refused($refund->id),
        };
    }
}
