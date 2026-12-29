<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/** One try to pay under one number of ours, as the company tells it. The amount is in paisa: paid is what it says, to the paisa. */
final readonly class BankTry
{
    /**
     * @param  string|null  $bankTranId  its own number of the money; always there on a valid try
     * @param  bool  $isRisky  the company would like a person to look at it
     * @param  string|null  $cardBrand  bKash, VISA...: all we keep of a card
     */
    public function __construct(
        public BankState $state,
        public ?string $bankTranId = null,
        public ?string $valId = null,
        public int $paisa = 0,
        public string $currency = 'BDT',
        public bool $isRisky = false,
        public ?string $cardBrand = null,
        public ?int $feePaisa = null,
        public ?CarbonImmutable $at = null,
    ) {}

    /** The company does not know our number. */
    public static function unknown(): self
    {
        return new self(BankState::Unknown);
    }
}
