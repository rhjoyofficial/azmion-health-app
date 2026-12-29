<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\WalletPayout;

/** Asks the bank what became of wallet money that was sent to a card, by the same plan as a refund (AskBankAboutRefund). */
final class AskBankAboutWalletPayout
{
    public function __construct(private readonly GatewayBinding $gateways, private readonly RecordWalletPayoutAnswer $record) {}

    public function handle(string $payoutId): void
    {
        $payout = WalletPayout::query()->with('payment')->find($payoutId);
        if ($payout?->payment === null || $payout->status !== 'initiated') {
            return;
        }
        $order = new RefundOrder((string) $payout->gateway_refund_no, (string) $payout->payment->gateway_bank_tran_id, $payout->amount_taka, $payout->gateway_refund_ref);
        try {
            $answer = $this->gateways->for($payout->payment->gateway)->refundState($order);
        } catch (GatewayFailed $e) {
            $this->record->notDecided($payoutId, isCancelled: $e->why === AskBankAboutRefund::CANCELLED);

            return;
        }
        match ($answer->state) {
            'done' => $this->record->arrived($payoutId, bankRef: $answer->bankRef),
            'refused' => $this->record->refused($payoutId),
            'processing' => $this->record->notDecided($payoutId, $answer->bankRef),
        };
    }
}
