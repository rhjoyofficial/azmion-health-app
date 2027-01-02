<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\Discount;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Models\Checkout;
use Carbon\CarbonImmutable;

/** What the pay page shows before a payment starts: both ways to pay, and what runs already (plan-WP-13 decisions 4 to 7, N11, N13). */
final readonly class CheckoutOffer
{
    /** An attempt of this login for the same thing. */
    public const string THIS = 'this';

    /** Another payment asks for an open due of the person. */
    public const string DUE = 'due';

    /**
     * @param  int  $walletTaka  what the wallet may give, with the part that an own running attempt still holds
     * @param  Quote|null  $withWallet  null: the wallet has nothing for this
     * @param  bool  $isPaidByAnother  another login of the family is at the bank with it now
     * @param  'this'|'due'|null  $running
     * @param  Checkout|null  $runs  the basket of the running payment; null also when this viewer may not know it
     * @param  string|null  $attemptId  its payment, for `this`
     * @param  bool  $usesWallet  the own payment that runs takes a part from the wallet: the choice the person made
     * @param  CarbonImmutable|null  $checkedUntil  money for it is looked at, until then at the latest; meanwhile StartPayment starts no other
     * @param  bool  $firstGoesBack  money that came for it before cannot buy it and goes back: this is a new payment
     * @param  Discount  $discount  what a code, tokens and the steps take off, before the bank's smallest sum
     */
    public function __construct(
        public PurposeFacts $facts,
        public bool $isOpen,
        public bool $isPractice,
        public int $walletTaka,
        public ?Quote $withWallet,
        public Quote $withoutWallet,
        public bool $isPaidByAnother,
        public ?string $running,
        public ?Checkout $runs,
        public ?string $attemptId,
        public bool $usesWallet,
        public ?CarbonImmutable $checkedUntil,
        public bool $firstGoesBack,
        public Discount $discount = new Discount,
    ) {}
}
