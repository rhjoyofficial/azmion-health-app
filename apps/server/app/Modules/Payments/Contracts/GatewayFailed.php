<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use RuntimeException;

/**
 * The payment company gave no usable answer. The message is a word of ours, never something it sent or the address that was called.
 *
 * About a refund it means one of two things. Only REFUND_CANCELLED is a word of the bank: it will not make this refund. Everything else
 * means that we do not know, and what nobody knows is never sent or given a second time.
 */
final class GatewayFailed extends RuntimeException
{
    public const string REFUND_CANCELLED = 'refund_cancelled';

    public function __construct(public readonly string $why)
    {
        parent::__construct("payment company: {$why}");
    }

    public function isCancelledRefund(): bool
    {
        return $this->why === self::REFUND_CANCELLED;
    }
}
