<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Booking\Actions\Booking\MoveRule;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\FreeSlots;

/**
 * "Another time": whether the booking may be moved now, and the free times of the same doctor, the same field and the same type
 * (plan-WP-12 decision 28). A time that overlaps another consult is not marked: a caregiver could read a hidden consult out of it.
 */
final class MoveOffers
{
    public function __construct(
        private readonly BookingParts $parts,
        private readonly FreeSlots $free,
        private readonly BookedWith $times,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  mixed  $askedDay  the ?day= of the page, whatever somebody wrote there
     * @return array<string, mixed>|null MoveOffer of types/booking-pages.d.ts; null when the state allows none
     */
    public function of(Booking $booking, mixed $askedDay): ?array
    {
        $now = $this->clock->now();
        if ($booking->status !== 'confirmed' || $booking->scheduled_start === null || $now->greaterThanOrEqualTo($booking->scheduled_start)) {
            return null;
        }
        $rule = MoveRule::now($booking, $booking->moves()->get(), $now, $this->parts->doctorCannotCome($booking));
        $byDay = [];
        if ($rule->refusal === null) {
            $lastDay = $this->free->lastDayEnds($now);
            for ($day = DhakaTime::dayStart($now); $day->lessThan($lastDay); $day = $day->addDay()) {
                $byDay[DhakaTime::date($day)] = [];
            }
            foreach ($this->freeOf($booking, DhakaTime::date($now), DhakaTime::date($lastDay->subSecond())) as $offer) {
                $byDay[DhakaTime::date($offer->startsAt)][] = $offer;
            }
        }
        $day = is_string($askedDay) && isset($byDay[$askedDay]) ? $askedDay : array_key_first(array_filter($byDay)) ?? DhakaTime::date($now);

        return [
            'url' => $rule->refusal === null ? "/app/people/{$booking->person_id}/bookings/{$booking->id}/move" : null,
            'movesLeft' => $rule->movesLeft,
            'until' => $rule->until?->toIso8601ZuluString(),
            'day' => $day,
            'days' => array_map(fn (string $one): array => ['day' => $one, 'free' => count($byDay[$one])], array_keys($byDay)),
            'times' => array_map(fn (SlotOffer $offer): array => [
                'id' => $offer->slotId, 'startsAt' => $offer->startsAt->toIso8601ZuluString(), 'endsAt' => $offer->endsAt->toIso8601ZuluString(), 'modes' => $offer->modes,
            ], $byDay[$day] ?? []),
        ];
    }

    /**
     * What is still free for this booking on the day of a time that was just refused.
     *
     * @return list<SlotOffer>
     */
    public function onDayOf(Booking $booking, string $slotId): array
    {
        $end = $this->times->ends([$slotId])[$slotId] ?? null;
        $day = $end === null ? null : DhakaTime::date($end->subSecond());

        return $day === null ? [] : $this->freeOf($booking, $day, $day);
    }

    /** @return list<SlotOffer> by start */
    private function freeOf(Booking $booking, string $firstDay, string $lastDay): array
    {
        $offers = $this->free->of((string) $booking->doctor_id, DhakaTime::dayStart($firstDay), DhakaTime::dayEnd($lastDay), $booking->mode === 'audio' ? 'audio' : 'video');

        return array_values(array_filter($offers, fn (SlotOffer $offer): bool => $offer->specialityId === $booking->speciality_id));
    }
}
