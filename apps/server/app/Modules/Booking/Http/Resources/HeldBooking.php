<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Resources;

use App\Core\Http\ETag;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;
use Illuminate\Http\JsonResponse;

/** The answer to a write of the app that concerns the state of a booking (`HeldBooking` of openapi.yaml). */
final class HeldBooking
{
    public function __construct(private readonly ConsultFacts $consults) {}

    /**
     * The answer itself, with the version of the row: the app sends it back as If-Match when it moves or cancels.
     *
     * @param  array<string, mixed>|null  $data  what stands around the booking; the booking alone without it
     */
    public function answer(Booking $booking, int $status = 200, ?array $data = null): JsonResponse
    {
        return new JsonResponse(['data' => $data ?? $this->of($booking)], $status, ['ETag' => ETag::forModel($booking)]);
    }

    /** @return array{id: string, number: string, person_id: string, status: string, scheduled_start: string|null, pay_by: string|null, fee_taka: int, consult_id: string|null} */
    public function of(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'number' => $booking->number,
            'person_id' => $booking->person_id,
            'status' => $booking->status,
            'scheduled_start' => $booking->scheduled_start?->toIso8601ZuluString(),
            'pay_by' => $booking->status === 'pending_payment' ? $booking->pay_by?->toIso8601ZuluString() : null,
            'fee_taka' => $booking->fee_taka,
            'consult_id' => $this->consults->of($booking->id)['id'] ?? null,
        ];
    }
}
