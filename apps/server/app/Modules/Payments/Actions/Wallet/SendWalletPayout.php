<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Wallet;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Refunds\AskBankAboutRefund;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\GatewayOff;
use App\Modules\Payments\Support\TranId;
use App\Modules\Payments\Support\WalletPayoutLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Sends wallet money back to the card or bKash number it came from, once (plan-WP-13 decision 29). As a refund is sent (SendRefund): our number
 * is stored and committed first, then the bank is called while no row is held. Whoever comes second finds it sent.
 */
final class SendWalletPayout
{
    public function __construct(
        private readonly GatewayBinding $gateways,
        private readonly WalletPayoutLock $lock,
        private readonly RecordWalletPayoutAnswer $record,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function handle(string $payoutId): void
    {
        $sent = $this->claim($payoutId);
        if ($sent === null) {
            return;
        }
        [$gateway, $order] = $sent;
        try {
            $answer = $this->gateways->for($gateway)->refund($order);
        } catch (GatewayFailed) {
            return; // It may or may not have been made. The row carries the time of our first question.
        }
        $answer->state === 'refused' ? $this->record->refused($payoutId) : $this->record->taken($payoutId, $answer->bankRef);
    }

    /** @return array{0: string, 1: RefundOrder}|null */
    private function claim(string $payoutId): ?array
    {
        return DB::transaction(function () use ($payoutId): ?array {
            [$payout, $payment] = $this->lock->take($payoutId) ?? [null, null];
            if ($payout === null || $payout->status !== 'approved' || $payment === null || $this->gateways->for($payment->gateway) instanceof GatewayOff) {
                return null;
            }
            $bankTranId = $payment->gateway_bank_tran_id ?? throw new LogicException("payment {$payment->id} has no number of the bank");
            $now = $this->clock->now();
            $payout->forceFill(['status' => 'initiated', 'gateway_refund_no' => TranId::next('R'), 'sent_at' => $now, 'checks' => 0,
                'next_check_at' => $now->addHours(AskBankAboutRefund::FIRST_AFTER_HOURS)])->save();
            $this->audit->audit('wallet_payout.initiated', $payout, ['status' => 'approved'], ['status' => $payout->status, 'amount_taka' => $payout->amount_taka]);

            return [$payment->gateway, new RefundOrder((string) $payout->gateway_refund_no, $bankTranId, $payout->amount_taka)];
        }, 3);
    }
}
