<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** Which heading of the bank's file is what (plan-WP-13 decision 43). Kept with each file: the next one begins with the headings of the last. */
final readonly class BankColumns
{
    public function __construct(public string $number, public string $amount, public string $fee, public ?string $day = null) {}

    /** @return array<string, string> what it is => the heading */
    public function toArray(): array
    {
        return array_filter(['number' => $this->number, 'amount' => $this->amount, 'fee' => $this->fee, 'day' => $this->day], is_string(...));
    }
}
