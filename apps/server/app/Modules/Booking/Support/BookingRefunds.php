<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Contracts\BackSum;
use App\Modules\Booking\Contracts\MoneyBack;
use App\Modules\Booking\Models\Booking;

/**
 * What goes back for a booking and where it is, for every page, the app and the copy of the data. While it is not sure, it has no sum.
 *
 * @phpstan-type RefundLine array{state: 'not_yet'|'second_person'|'on_its_way'|'given_back'|'nothing', taka: int|null, walletTaka: int, nettedTaka: int, reason: string|null, decidedAt: string}
 */
final class BookingRefunds
{
    public function __construct(private readonly MoneyBack $money) {}

    /**
     * @param  list<Booking>  $bookings  the same questions for one and for many
     * @return array<string, RefundLine|null> by booking id; null: nothing was decided
     */
    public function of(array $bookings): array
    {
        $sums = $this->money->of(array_map(static fn (Booking $one): string => $one->id, $bookings));
        $lines = [];
        foreach ($bookings as $booking) {
            $back = $sums[$booking->id] ?? null;
            $decidedAt = $booking->refund_decided_at ?? $back?->decidedAt;
            if ($decidedAt === null) {
                $lines[$booking->id] = null;

                continue;
            }
            $state = self::state($booking, $back);
            $isKnown = ! in_array($state, ['not_yet', 'second_person'], true);
            $lines[$booking->id] = [
                'state' => $state,
                'taka' => $isKnown ? ($back->backTaka ?? 0) : null,
                'walletTaka' => $isKnown ? ($back->walletTaka ?? 0) : 0,
                'nettedTaka' => $back->nettedTaka ?? 0,
                'reason' => $booking->refund_reason,
                'decidedAt' => $decidedAt->toIso8601ZuluString(),
            ];
        }

        return $lines;
    }

    /** @return 'not_yet'|'second_person'|'on_its_way'|'given_back'|'nothing' what was decided is said before what still waits */
    private static function state(Booking $booking, ?BackSum $back): string
    {
        return match (true) {
            $back !== null && $back->backTaka > 0 => $back->isGiven ? 'given_back' : 'on_its_way',
            $back !== null && $back->isAsked => 'second_person',
            $booking->refund_settled_at === null && ($booking->refund_bp ?? 0) > 0 => 'not_yet',
            default => 'nothing',
        };
    }
}
