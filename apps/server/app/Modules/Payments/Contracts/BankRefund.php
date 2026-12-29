<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What the company says about a refund. */
final readonly class BankRefund
{
    /** @param 'done'|'processing'|'refused' $state */
    public function __construct(public string $state, public ?string $bankRef = null) {}
}
