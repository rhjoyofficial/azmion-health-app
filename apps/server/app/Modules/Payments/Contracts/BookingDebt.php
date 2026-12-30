<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** A booking as the money sees it: its price of now, and what is owed back of it. */
final readonly class BookingDebt
{
    /**
     * @param  int  $feeTaka  the fee of now, after a pass that of the new doctor
     * @param  int|null  $refundBp  null: nothing is owed
     * @param  int|null  $ruleBp  what the rules alone would give, when the office gave more; else the same as $refundBp
     * @param  string|null  $refundTo  original_method, wallet, or null: nobody was asked
     * @param  string|null  $decidedBy  the login that cancelled, or that overruled a no-show; null for the system
     * @param  bool  $personIsBookable  false: removed or on the way to deletion, so money goes back the way it came
     * @param  bool  $isOver  the consult is over or was cancelled: a refund by hand may take the doctor's part back too
     */
    public function __construct(
        public string $bookingId,
        public string $personId,
        public int $feeTaka,
        public ?int $refundBp,
        public ?int $ruleBp,
        public ?string $reason,
        public ?string $refundTo,
        public ?string $decidedBy,
        public bool $isSettled,
        public bool $personIsBookable,
        public bool $isOver,
    ) {}
}
