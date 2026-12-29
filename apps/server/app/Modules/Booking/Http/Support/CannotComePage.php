<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Core\Http\ETag;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingKindRule;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\PassMoneyNotOpen;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\FreeAtTime;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\PublicFees;
use Illuminate\Support\Str;

/**
 * "The doctor cannot come" (DC-21, plan-WP-19 decision 16; CannotComePage of types/booking-pages.d.ts): the doctors who are free at the
 * same time with their price, the other free times of this doctor, or the offer that waits for the patient. It decides nothing:
 * ActForDoctor asks all of it again under the locks. The caller has asked BookingPolicy::actForDoctor().
 */
final class CannotComePage
{
    /** One page of doctors; the next one begins after the last of them. */
    private const int ROWS = 20;

    public function __construct(
        private readonly BookedWith $with,
        private readonly MoveOffers $times,
        private readonly FreeAtTime $freeAt,
        private readonly NotTheirDoctor $notTheirs,
        private readonly PublicFees $fees,
        private readonly PassMoney $money,
        private readonly Interventions $interventions,
        private readonly ConsultFacts $consults,
        private readonly DoctorBookingRows $rows,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  'console'|'admin'  $surface
     * @param  mixed  $day  the ?day= of the page
     * @param  mixed  $after  the ?after= of the page: the last doctor of the page before
     * @return array<string, mixed> CannotComePage
     */
    public function props(User $by, Booking $booking, string $surface, mixed $day, mixed $after): array
    {
        // The version first: a change while this page is made leaves it with an old version, never with a new one over old facts.
        $version = ETag::of('bookings', $booking->id);
        $booking = $booking->fresh() ?? $booking;
        $closed = $this->closed($booking);
        $own = ApprovedDoctor::idOf($by) === $booking->doctor_id;
        $row = $this->rows->of([$booking])[0];
        $base = "/{$surface}/bookings/{$booking->id}";

        return [
            'booking' => [
                'startsAt' => $row['startsAt'], 'endsAt' => $row['endsAt'], 'mode' => $booking->mode, 'number' => $surface === 'admin' ? $booking->number : null,
                // A supervisor learns that a consult needs a doctor, not whose it is.
                'patientName' => $own ? $row['patientName'] : null,
            ],
            'doctor' => $own ? null : $this->with->doctors([(string) $booking->doctor_id])[$booking->doctor_id] ?? null,
            'version' => $version,
            'onceKey' => (string) Str::uuid7(),
            'actUrl' => $closed === null ? "{$base}/cannot-come" : null,
            'backUrl' => $surface === 'admin' ? $base : '/console/bookings',
            'closed' => $closed,
            'offer' => $closed === null ? $this->offer($booking) : null,
            'pass' => $closed === null ? $this->pass($by, $booking, "{$base}/pass-doctors", $after) : null,
            'times' => $closed === null ? $this->times->calendar($booking, $day) : null,
        ];
    }

    /** @return 'by_the_hour'|'not_open'|'too_late'|null why nothing can be done here; null: it can */
    private function closed(Booking $booking): ?string
    {
        return match (true) {
            $booking->kind === BookingKind::Instant->value => 'by_the_hour',
            $booking->status !== BookingStatus::Confirmed->value || $booking->scheduled_start === null || $booking->slot_id === null => 'not_open',
            $this->clock->now()->greaterThanOrEqualTo($booking->scheduled_start), ($this->consults->of($booking->id)['status'] ?? null) !== 'waiting' => 'too_late',
            default => null,
        };
    }

    /** @return array{doctor: array<string, mixed>|null, differenceTaka: int, until: string}|null */
    private function offer(Booking $booking): ?array
    {
        $offer = $this->interventions->pendingOf($booking->id);

        return $offer === null || $offer->decisionDueAt === null ? null : [
            'doctor' => $this->with->doctors([(string) $offer->newDoctorId])[$offer->newDoctorId] ?? null,
            'differenceTaka' => (int) $offer->differenceTaka, 'until' => $offer->decisionDueAt->toIso8601ZuluString(),
        ];
    }

    /** @return array{isOpen: bool, doctors: list<array<string, mixed>>, nextUrl: string|null} */
    private function pass(User $by, Booking $booking, string $url, mixed $after): array
    {
        if ($this->money instanceof PassMoneyNotOpen || $booking->scheduled_start === null) {
            return ['isOpen' => false, 'doctors' => [], 'nextUrl' => null];
        }
        $mine = ApprovedDoctor::idOf($by);
        $after = is_string($after) && Str::isUuid($after) ? strtolower($after) : null;
        $offers = $this->freeAt->of((string) $booking->speciality_id, $booking->scheduled_start, $booking->mode === 'audio' ? 'audio' : 'video',
            array_values(array_unique(array_filter([$booking->doctor_id, $mine]))), $after, self::ROWS + 1);
        $hasMore = count($offers) > self::ROWS;
        $offers = array_slice($offers, 0, self::ROWS);
        $ids = array_map(static fn (SlotOffer $offer): string => $offer->doctorId, $offers);
        $prices = $this->prices($booking, $ids);
        $close = $this->notTheirs->of($booking, $ids);
        $lines = $this->with->doctors($ids);

        $doctors = [];
        foreach ($offers as $offer) {
            $price = $prices[$offer->doctorId] ?? null;
            // Without a price nobody can be sold, and somebody of the patient's own side never gets them.
            if ($price !== null && ! in_array($offer->doctorId, $close, true)) {
                $doctors[] = ['slotId' => $offer->slotId, 'doctor' => $lines[$offer->doctorId] ?? null, 'feeTaka' => $price, 'differenceTaka' => $price - $booking->fee_taka];
            }
        }

        return ['isOpen' => true, 'doctors' => $doctors, 'nextUrl' => $hasMore ? $url.'?after='.$ids[self::ROWS - 1] : null];
    }

    /**
     * @param  list<string>  $doctorIds
     * @return array<string, int> taka by doctor id: the price of today for the kind and the type of this booking
     */
    private function prices(Booking $booking, array $doctorIds): array
    {
        $kind = BookingKindRule::feeKind(BookingKind::from($booking->kind));
        $prices = [];
        foreach ($doctorIds === [] ? [] : $this->fees->of($doctorIds, $this->clock->now()) as $row) {
            if ($row->speciality_id === $booking->speciality_id && $row->booking_kind === $kind && $row->mode === $booking->mode) {
                $prices[$row->doctor_id] = (int) $row->fee_taka;
            }
        }

        return $prices;
    }
}
