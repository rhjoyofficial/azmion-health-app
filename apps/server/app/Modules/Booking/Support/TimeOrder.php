<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingKind;
use InvalidArgumentException;

/**
 * What somebody wants to book: one time, by video or audio, at the price the page showed. A controller fills the first four
 * and nothing else; `kind`, `proof` and `assist` come from an Action that has checked the right to them (decisions 4 and 19).
 */
final readonly class TimeOrder
{
    /** @param  'video'|'audio'  $mode */
    public function __construct(
        public string $slotId,
        public string $mode,
        public int $feeShownTaka,
        public ?string $dangerCheckId,
        public BookingKind $kind = BookingKind::Scheduled,
        public ?KindProof $proof = null,
        public ?Assist $assist = null,
    ) {
        if (! $kind->needsSlot() && $kind !== BookingKind::AlertFollowup) {
            throw new InvalidArgumentException('an instant consult has no time: it is sold by the queue');
        }
    }
}
