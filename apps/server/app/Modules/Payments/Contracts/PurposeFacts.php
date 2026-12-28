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
     */
    public function __construct(
        public string $personId,
        public bool $wanted,
        public ?CarbonImmutable $payBy,
        public int $feeTaka,
        public int $platformFeeBp,
        public ?string $doctorId,
        public bool $byTheHour,
    ) {}
}
