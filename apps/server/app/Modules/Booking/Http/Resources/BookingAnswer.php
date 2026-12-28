<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Resources;

use App\Core\Time\Clock;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Http\Support\MyBookingPages;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\RefundRule;
use App\Modules\Doctors\Support\CannotCome;
use Illuminate\Database\Eloquent\Collection;

/** The bookings of the app as openapi.yaml shapes them: `Booking` for the patient's side and a reader, `DoctorBooking` for its doctor. */
final class BookingAnswer
{
    public function __construct(private readonly BookingParts $parts, private readonly CannotCome $cannotCome, private readonly Clock $clock) {}

    /**
     * @param  list<Booking>  $bookings  one page of the list, or one booking: the same number of reads
     * @param  bool  $side  false for a reader: what only the side may know is not there
     * @return array<string, array<string, mixed>> ApiBooking by booking id
     */
    public function of(array $bookings, bool $side): array
    {
        $facts = $this->parts->factsOf($bookings);
        $out = MyBookingPages::outOf($bookings, $this->cannotCome);
        if ($side) {
            (new Collection($bookings))->load('moves');
        }
        $refunds = $side ? $this->parts->refundsOf($bookings) : [];
        $shares = [];
        foreach ($side ? $bookings : [] as $booking) {
            $shares[$booking->id] = $this->cancelShare($booking, isset($out[$booking->id]));
        }
        $offers = $this->parts->offeredBackOf($bookings, $shares);

        $answers = [];
        foreach ($bookings as $booking) {
            $fact = $facts[$booking->id];
            $isOut = isset($out[$booking->id]);
            $answers[$booking->id] = [
                'id' => $booking->id,
                'number' => $booking->number,
                'person_id' => $booking->person_id,
                'doctor' => $booking->doctor_id === null ? null : [
                    'id' => $booking->doctor_id, 'name' => $fact['doctor']['name'], 'title' => $fact['doctor']['title'], 'bmdc_number' => $fact['doctor']['bmdcNumber'],
                ],
                'scheduled_start' => $fact['startsAt'],
                'scheduled_end' => $fact['endsAt'],
                'mode' => $booking->mode,
                'label' => $booking->label,
                'status' => $booking->status,
                'doctor_cannot_come' => $isOut,
                'fee_taka' => $booking->fee_taka,
                ...($side ? [
                    'pay_by' => $booking->status === 'pending_payment' ? $booking->pay_by?->toIso8601ZuluString() : null,
                    'cancel_share_bp' => $shares[$booking->id],
                    'cancel_taka' => $offers[$booking->id]['backTaka'] ?? null,
                    'refund_taka' => $refunds[$booking->id]['taka'] ?? null,
                    'refund_state' => $refunds[$booking->id]['state'] ?? null,
                ] : []),
            ];
        }

        return $answers;
    }

    /** @return array<string, mixed> ApiDoctorBooking: no number, no price, nobody's name */
    public function forDoctor(Booking $booking): array
    {
        $fact = $this->parts->facts($booking);

        return ['id' => $booking->id, 'scheduled_start' => $fact['startsAt'], 'scheduled_end' => $fact['endsAt'], 'mode' => $booking->mode, 'label' => $booking->label, 'status' => $booking->status];
    }

    /** What a cancel gives back now; null when nothing was paid, or it cannot be cancelled any more. */
    private function cancelShare(Booking $booking, bool $doctorCannotCome): ?int
    {
        $now = $this->clock->now();
        if ($booking->status !== 'confirmed' || $booking->scheduled_start === null || $now->greaterThanOrEqualTo($booking->scheduled_start)) {
            return null;
        }

        return RefundRule::patientCancels($booking, $booking->moves, $now, $doctorCannotCome)->bp;
    }
}
