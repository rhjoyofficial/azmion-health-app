<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Core\Audit\AuditLogger;
use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Booking\Support\OpenOffer;
use App\Modules\Booking\Support\TimesOfBooking;
use App\Modules\Booking\Support\UpcomingBookings;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\BookedWith;
use App\Modules\Doctors\Support\CannotCome;
use App\Modules\Doctors\Support\SlotDesk;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Takes a paid booking to another free time of the same doctor (plan-WP-12 decision 28). The booking stays: number, consult, form,
 * consent, price and payment; `booking_moves` keeps the old time.
 *
 * A move asks what a new booking asks, under the same locks in the same order: the person, the login, both times by their ids, the
 * booking. Then five writes in the one order the database lets through: the new time is held, the booking lets go, the old time is
 * free, the booking takes the new time, the new time is booked. All of it or nothing: nobody ever has two times or none.
 *
 * The same login that moves twice to one time (a double press) gets the moved booking again and nothing is written.
 */
final class MoveBooking
{
    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly BookablePerson $bookable,
        private readonly BookedWith $times,
        private readonly SlotDesk $slots,
        private readonly DoctorOfOwnSide $ownSide,
        private readonly TimesOfBooking $bookingTimes,
        private readonly OpenOffer $offers,
        private readonly CannotCome $cannotCome,
        private readonly UpcomingBookings $upcoming,
        private readonly SettingsService $settings,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @return Booking at its new time
     *
     * @throws BookingProblem not_open_any_more, too_late_to_move, no_moves_left, own_doctor, time_clash, slot_taken (409)
     * @throws StaleWrite the page is older than the booking
     * @throws NotFoundHttpException this login does not act for the person, or sees no such booking
     */
    public function handle(User $mover, string $personId, string $bookingId, string $slotId, string $version): Booking
    {
        $slotId = strtolower($slotId);
        DB::transaction(function () use ($mover, $personId, $bookingId, $slotId, $version): void {
            $person = $this->guard->hold($personId);
            $basis = $this->access->side($mover, $personId);
            $this->signedIn->assert($mover->id);
            if (! $this->bookable->is($personId)) {
                throw new NotFoundHttpException;
            }
            $oldSlotId = (string) $this->access->find($mover, $personId, $bookingId)->slot_id;
            $offered = $this->lockTimes($bookingId, $oldSlotId, $slotId);
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            if ($this->isDoneAlready($booking, $mover, $slotId)) {
                return;
            }
            // Every move gives the booking a new version, so from here on the locked old time is its time.
            ETag::check('bookings', $booking->id, $version);

            $cause = $this->cause($booking);
            // Somebody may have been given the care of the patient since the booking.
            $this->ownSide->assertNot((string) $booking->doctor_id, $personId, $mover);
            if ($this->upcoming->clashes($personId, $slotId, $booking->id)) {
                throw BookingProblem::timeClash($basis, $person->display_name);
            }
            $new = $this->hold($booking, $slotId);
            // Another time is an answer too: the offer of another doctor ends.
            $this->offers->end($booking, Intervention::DECLINED, $mover, $offered);
            $this->write($booking, $oldSlotId, $new, $cause, $mover);
        }, 3);

        return Booking::query()->findOrFail($bookingId);
    }

    /** Both times by their ids, as everybody who takes two. A time that is not there is not free. */
    private function lockTimes(string $bookingId, string $oldSlotId, string $newSlotId): ?string
    {
        $ids = array_values(array_unique([$oldSlotId, $newSlotId]));
        if (count($this->times->ends($ids)) !== count($ids)) {
            throw new BookingProblem('slot_taken', field: 'slot');
        }

        return $this->bookingTimes->lock($bookingId, $ids);
    }

    private function isDoneAlready(Booking $booking, User $mover, string $slotId): bool
    {
        return $booking->slot_id === $slotId && $booking->status === BookingStatus::Confirmed->value
            && $booking->moves()->orderByDesc('moved_at')->orderByDesc('id')->value('moved_by') === $mover->id;
    }

    /** May it be moved now, and does this move count? */
    private function cause(Booking $booking): string
    {
        if ($booking->status !== BookingStatus::Confirmed->value) {
            throw new BookingProblem('not_open_any_more');
        }
        $rule = MoveRule::now($booking, $booking->moves()->get(), $this->clock->now(), $this->cannotCome->is((string) $booking->slot_id));
        if ($rule->refusal !== null) {
            throw new BookingProblem($rule->refusal);
        }

        return $rule->cause;
    }

    /** One UPDATE that asks everything a sale asks; the same doctor and the same field, so the price stays true. */
    private function hold(Booking $booking, string $slotId): SlotOffer
    {
        $now = $this->clock->now();
        $offer = $this->slots->hold($slotId, $booking->mode === 'audio' ? 'audio' : 'video', $now->addMinutes($this->settings->int('booking.hold_minutes')), $now);
        if ($offer === null || $offer->doctorId !== $booking->doctor_id || $offer->specialityId !== $booking->speciality_id) {
            throw new BookingProblem('slot_taken', field: 'slot');
        }

        return $offer;
    }

    private function write(Booking $booking, string $oldSlotId, SlotOffer $new, string $cause, User $mover): void
    {
        $from = $booking->scheduled_start;
        $booking->transitionTo(BookingStatus::Rescheduled, $cause, $mover);
        $this->slots->free($oldSlotId);
        $booking->forceFill([
            'slot_id' => $new->slotId, 'scheduled_start' => $new->startsAt,
            'doctor_out_since' => null, 'doctor_out_called_at' => null, 'doctor_out_called_by' => null,
        ])->transitionTo(BookingStatus::Confirmed, $cause, $mover);
        $this->slots->take($new->slotId, $booking->id);

        BookingMove::query()->create([
            'booking_id' => $booking->id, 'from_start' => $from, 'to_start' => $new->startsAt, 'moved_by' => $mover->id, 'cause' => $cause, 'moved_at' => $this->clock->now(),
        ]);
        $this->audit->audit('booking.moved', $booking, ['slot_id' => $oldSlotId, 'scheduled_start' => $from], ['slot_id' => $new->slotId, 'scheduled_start' => $new->startsAt], $cause);
        $this->notices->patient($booking, BookingNotices::MOVED);
        $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_MOVED);
        DB::afterCommit(static fn () => BookingMoved::dispatch($booking->id));
    }
}
