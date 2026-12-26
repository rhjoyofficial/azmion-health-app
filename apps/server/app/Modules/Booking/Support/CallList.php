<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\CannotCome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Whom the office calls because the doctor cannot come (plan-WP-12 decision 31): paid consults that are still to come. Asked now and
 * by its cause, never read from a mark: the mark of the reconcile and the mark of our own job only say where to look.
 */
final class CallList
{
    public function __construct(private readonly CannotCome $cannotCome, private readonly Clock $clock) {}

    /** Still to come: only such a booking can lose its doctor. */
    public function isToCome(Booking $booking): bool
    {
        return $booking->status === BookingStatus::Confirmed->value && $booking->scheduled_start?->greaterThan($this->clock->now()) === true;
    }

    /**
     * @param  list<Booking>  $bookings
     * @return array<string, true> by booking id
     */
    public function out(array $bookings): array
    {
        $slots = [];
        foreach ($bookings as $booking) {
            if ($booking->slot_id !== null && $this->isToCome($booking)) {
                $slots[$booking->slot_id] = $booking->id;
            }
        }

        return array_fill_keys(array_map(fn (string $slotId): string => $slots[$slotId], $this->cannotCome->among(array_keys($slots))), true);
    }

    /**
     * Those whose doctor cannot come, and those who were called although the doctor can come after all.
     *
     * @param  Builder<covariant Model>  $bookings  of Booking
     */
    public function narrow(Builder $bookings): void
    {
        $now = $this->clock->now();
        $toCome = fn (): Builder => Booking::query()->where('status', BookingStatus::Confirmed->value)->where('scheduled_start', '>', $now);
        $marked = $toCome()->whereNotNull('doctor_out_since')->whereNotNull('slot_id')->pluck('slot_id')->all();
        $out = $this->cannotCome->among(array_values(array_unique([...$this->cannotCome->candidates($now), ...$marked])));

        $bookings->where('bookings.status', BookingStatus::Confirmed->value)->where('bookings.scheduled_start', '>', $now)
            ->where(fn (Builder $either) => $either->whereIn('bookings.slot_id', $out)->orWhereNotNull('bookings.doctor_out_called_at'));
    }
}
