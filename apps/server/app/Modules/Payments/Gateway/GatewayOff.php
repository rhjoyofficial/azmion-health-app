<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

use App\Modules\Payments\Contracts\BankPage;
use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\RefundOrder;

/**
 * No payment company can be reached from here. It answers every call with GatewayFailed, which means "nothing is known, ask again", so a
 * payment of before is neither paid nor given up by it. The two facts about the company are true all the same: the books need them.
 */
final readonly class GatewayOff implements PaymentGateway
{
    public function __construct(private string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function minimumTaka(): int
    {
        return GatewayBinding::MINIMUM_TAKA;
    }

    public function clearingAccount(): string
    {
        return GatewayBinding::CLEARING;
    }

    public function open(PaymentOrder $order): BankPage
    {
        throw new GatewayFailed('switched off');
    }

    public function ask(string $tranId, ?string $valId = null): array
    {
        throw new GatewayFailed('switched off');
    }

    public function refund(RefundOrder $order): BankRefund
    {
        throw new GatewayFailed('switched off');
    }

    public function refundState(RefundOrder $order): BankRefund
    {
        throw new GatewayFailed('switched off');
    }
}
