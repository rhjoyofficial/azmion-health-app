<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use RuntimeException;

/** The payment company gave no usable answer. The message is a word of ours, never something it sent or the address that was called. */
final class GatewayFailed extends RuntimeException
{
    public function __construct(public readonly string $why)
    {
        parent::__construct("payment company: {$why}");
    }
}
