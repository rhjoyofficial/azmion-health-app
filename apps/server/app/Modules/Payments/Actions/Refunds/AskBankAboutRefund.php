<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Refund;

/**
 * Asks the bank what became of a refund that was sent (plan-WP-13 decision 24): six hours after it left, then every day, until the bank
 * gives a clear word or two people have looked into its panel. No row is held while it is asked.
 */
final class AskBankAboutRefund
{
    public const int FIRST_AFTER_HOURS = 6;

    /** The bank cancelled it, and does not say whether the patient has the money. */
    public const string CANCELLED = 'refund_cancelled';

    public function __construct(private readonly GatewayBinding $gateways, private readonly RecordRefundAnswer $record) {}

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
            $this->record->notDecided($refundId, isCancelled: $e->why === self::CANCELLED);

            return;
        }
        match ($answer->state) {
            'done' => $this->record->arrived($refundId, bankRef: $answer->bankRef),
            'refused' => $this->record->refused($refundId),
            'processing' => $this->record->notDecided($refundId, $answer->bankRef),
        };
    }
}
