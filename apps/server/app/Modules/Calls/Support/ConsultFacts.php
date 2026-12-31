<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Modules\Calls\Models\Consult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What Booking needs to know of the consult behind a booking, as plain values: only the Calls module uses its own models. No
 * health word is in it.
 *
 * @phpstan-type ConsultFact array{id: string, status: string, consentRecordId: string|null, closedAt: \Carbon\CarbonImmutable|null}
 */
final class ConsultFacts
{
    /** Nothing more is written about these. */
    public const array OVER = ['closed', 'cancelled'];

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

    public function bookingOf(string $consultId): ?string
    {
        return Consult::query()->whereKey($consultId)->value('booking_id');
    }

    /**
     * The consults of a person that are to come, run, or wait for the doctor to close them.
     *
     * @return list<string>
     */
    public function openOf(string $personId): array
    {
        return array_values(Consult::query()->where('person_id', $personId)->whereNotIn('status', self::OVER)->pluck('id')->all());
    }

    /** What the consult says itself, and nobody took the consent back in its call. The person's own answer of today is asked beside it (AiListeningStatus). */
    public function mayAiListen(string $consultId): bool
    {
        return Consult::query()->whereKey($consultId)->where('ai_listening_allowed', true)->exists() && ! OpenPiece::isShutByPatient($consultId);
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

    /**
     * Whose consult it is, by its own id; null for an unknown id and for what is no id.
     *
     * @return array{personId: string, bookingId: string|null, status: string}|null
     */
    public function byId(string $consultId): ?array
    {
        $consult = Str::isUuid($consultId) ? Consult::query()->find($consultId, ['id', 'person_id', 'booking_id', 'status']) : null;

        return $consult === null ? null : ['personId' => $consult->person_id, 'bookingId' => $consult->booking_id, 'status' => $consult->status];
    }

    /** @return Builder<Consult> the ids of every consult of a person, for a sub-query */
    public function idsOf(string $personId): Builder
    {
        return Consult::query()->select('id')->where('person_id', $personId);
    }
}
