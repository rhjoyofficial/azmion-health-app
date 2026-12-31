<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** What a basket is for, as its module knows it now. */
final readonly class PurposeFacts
{
    /**
     * @param  bool  $wanted  a payment may start: it is still to be paid
     * @param  CarbonImmutable|null  $payBy  until when
     * @param  int  $feeTaka  the fee of the doctor, frozen on the day of the booking
     * @param  int  $platformFeeBp  our part of it, frozen as well
     * @param  bool  $byTheHour  the doctor is paid by the hour: no share, and never `pass_through` (decision 19)
     * @param  bool  $isDifference  the difference to a dearer doctor: a line of its own, and no service charge on top, which was paid with
     *                              the booking
     * @param  list<string>|null  $onlyDues  the open dues that are paid with it; null: every one of the person (decision 31)
     * @param  SaleFacts|null  $sale  a partner delivers it: then no doctor has a part, and $feeTaka is the whole price
     * @param  bool  $isHelped  a health worker made it with the patient, so either of the two may come back from the bank
     */
    public function __construct(
        public string $personId,
        public bool $wanted,
        public ?CarbonImmutable $payBy,
        public int $feeTaka,
        public int $platformFeeBp,
        public ?string $doctorId,
        public bool $byTheHour,
        public bool $isDifference = false,
        public ?array $onlyDues = null,
        public ?SaleFacts $sale = null,
        public bool $isHelped = false,
    ) {}

    /** An order at a partner (plan-WP-22 decision 19). A due of a consult is not dragged into it: it is paid with the next consult, or alone. */
    public static function ofSale(string $personId, bool $wanted, ?CarbonImmutable $payBy, int $priceTaka, SaleFacts $sale): self
    {
        return new self($personId, $wanted, $payBy, $priceTaka, 0, null, false, onlyDues: [], sale: $sale);
    }
}
