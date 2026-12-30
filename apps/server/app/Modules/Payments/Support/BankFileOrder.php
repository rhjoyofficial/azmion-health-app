<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** A file of the bank as finance gives it: what it is of, the days it is about, and the sum that came into our bank account. */
final readonly class BankFileOrder
{
    /**
     * @param  string  $gateway  the payment company
     * @param  string  $from  first day (Dhaka) of the payments in it, YYYY-MM-DD
     * @param  string  $to  last day
     * @param  int  $paidPaisa  from the statement of our bank: the file has to add up to the same
     */
    public function __construct(
        public string $gateway,
        public string $path,
        public string $name,
        public BankColumns $columns,
        public string $from,
        public string $to,
        public int $paidPaisa,
    ) {}
}
