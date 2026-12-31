<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\DiscountParts;

/** What OpenRefund is told about a refund of a consult: how much, why, who bears it, where it goes. */
final readonly class ConsultRefund
{
    /**
     * @param  'booking'|'refund_by_hand'|'booking_intervention'  $sourceType  of the entry: the debt of the booking, the id made with a request by hand, or the
     *                                                                         pass
     * @param  string  $causeRef  `refunds.cause_ref`, the same on every row
     * @param  int  $backTaka  what goes back, an open due of the booking included
     * @param  int  $ownBaseTaka  the base of this refund alone; the row shows it
     * @param  int  $baseTaka  the running base after it (RefundParts)
     * @param  bool  $weAlone  the doctor keeps their part; the base is not moved
     * @param  int  $bp  of the price, for the row and the page
     * @param  bool  $toCard  the way it was paid; false: into the wallet
     * @param  string|null  $approvedBy  null: the system, by a rule
     * @param  array<string, mixed>  $snapshot  the rule as it was, for the row
     * @param  DiscountParts  $discounts  what goes back of our discounts with it (ConsultMoney)
     */
    public function __construct(
        public string $bookingId,
        public string $sourceType,
        public string $sourceId,
        public string $reason,
        public string $causeRef,
        public int $backTaka,
        public int $ownBaseTaka,
        public int $baseTaka,
        public bool $weAlone,
        public int $bp,
        public bool $toCard,
        public ?string $requestedBy = null,
        public ?string $approvedBy = null,
        public bool $needsSecond = false,
        public array $snapshot = [],
        public DiscountParts $discounts = new DiscountParts,
    ) {}
}
