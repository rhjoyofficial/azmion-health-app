<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\WalletPayout;
use LogicException;

/** Asks the bank what became of wallet money that was sent to a card, by the same plan as a refund (AskBankAboutRefund). */
final class AskBankAboutWalletPayout
{
    public function __construct(private readonly GatewayBinding $gateways, private readonly RecordWalletPayoutAnswer $record) {}

    public function handle(string $payoutId): void
    {
        $payout = WalletPayout::query()->with('payment')->find($payoutId);
        if ($payout?->payment === null || $payout->gateway_refund_no === null) {
            return;
        }
        if ($payout->status === 'failed') {
            if ($payout->next_check_at !== null) {
                $this->record->late($payoutId, $this->read($payout)[0]);
            }

            return;
        }
        if ($payout->status !== 'initiated') {
            return;
        }
        [$said, $bankRef] = $this->read($payout);
        match ($said) {
            'done' => $this->record->arrived($payoutId, bankRef: $bankRef),
            'refused' => $this->record->refused($payoutId),
            default => $this->record->notDecided($payoutId, $bankRef, isCancelled: $said === 'cancelled'),
        };
    }

    /**
     * What the bank says now, and nothing is written. Never call it while a row is held.
     *
     * @return array{0: 'done'|'refused'|'processing'|'cancelled'|'no_answer', 1: string|null} and the bank's own number
     */
    public function read(WalletPayout $payout): array
    {
        $payment = $payout->payment ?? throw new LogicException("wallet payout {$payout->id} went to no card");
        $order = new RefundOrder((string) $payout->gateway_refund_no, (string) $payment->gateway_bank_tran_id, $payout->amount_taka, $payout->gateway_refund_ref);
        try {
            $answer = $this->gateways->for($payment->gateway)->refundState($order);
        } catch (GatewayFailed $e) {
            return [$e->why === AskBankAboutRefund::CANCELLED ? 'cancelled' : 'no_answer', null];
        }

        return [$answer->state, $answer->bankRef];
    }
}
