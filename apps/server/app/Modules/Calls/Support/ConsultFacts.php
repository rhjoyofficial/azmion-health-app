<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\Consult;

/**
 * What Booking needs to know of the consult behind a booking, as plain values: only the Calls module uses its own models. No
 * health word is in it.
 *
 * @phpstan-type ConsultFact array{id: string, status: string, consentRecordId: string|null, closedAt: \Carbon\CarbonImmutable|null}
 */
final class ConsultFacts
{
    /** @return ConsultFact|null */
    public function of(string $bookingId): ?array
    {
        return $this->ofMany([$bookingId])[$bookingId] ?? null;
    }

    /**
     * @param  list<string>  $consultIds
     * @return list<string> the bookings of these consults
     */
    public function bookingIdsOf(array $consultIds): array
    {
        return $consultIds === [] ? [] : array_values(Consult::query()->whereIn('id', $consultIds)->pluck('booking_id')->filter()->all());
    }

    /**
     * @param  list<string>  $bookingIds
     * @return array<string, ConsultFact> by booking id
     */
    public function ofMany(array $bookingIds): array
    {
        $facts = [];
        foreach (Consult::query()->whereIn('booking_id', $bookingIds)->get(['id', 'booking_id', 'status', 'consent_record_id', 'closed_at']) as $consult) {
            $facts[$consult->booking_id] = ['id' => $consult->id, 'status' => $consult->status, 'consentRecordId' => $consult->consent_record_id, 'closedAt' => $consult->closed_at];
        }

        return $facts;
    }
}
