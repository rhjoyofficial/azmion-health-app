<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** One line of the bank's file, in paisa. Below zero: money that went back. */
final readonly class BankRow
{
    public function __construct(public int $line, public string $number, public int $amountPaisa, public int $feePaisa, public ?string $day) {}

    public function isRefund(): bool
    {
        return $this->amountPaisa < 0;
    }
}
