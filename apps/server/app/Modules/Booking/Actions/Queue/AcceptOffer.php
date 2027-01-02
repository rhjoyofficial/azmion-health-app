<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingLabel;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\OwnOffer;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutyAvailabilityPort;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The duty doctor says yes (plan-WP-12 decision 39): person, seat, booking, entry, consult, in this order. The doctor is asked again under the
 * lock of the seat: on a running shift, switched on, approved, in date, with the role and the login. Then the patient is theirs, the
 * seat is busy, and the patient's side sees name, degree and BMDC number at once.
 *
 * One second too late is `offer_expired`. A second press on a yes that was taken gets the same booking again.
 */
final class AcceptOffer
{
    public function __construct(
        private readonly OwnOffer $offers,
        private readonly PersonGuard $people,
        private readonly DutySeats $seats,
        private readonly DutyAvailabilityPort $duty,
        private readonly NotTheirDoctor $notTheirs,
        private readonly GiveConsultDoctor $giveDoctor,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws BookingProblem offer_expired (409)
     * @throws NotFoundHttpException it never was an offer to this doctor's shift
     * @throws AuthorizationException the login may not answer offers
     */
    public function handle(User $user, string $entryId): Booking
    {
        Gate::forUser($user)->authorize(BookingPermissions::OFFER_ANSWER);
        [$doctorId, $seen] = $this->offers->open($user, $entryId);

        $bookingId = DB::transaction(function () use ($user, $doctorId, $seen): string {
            // Held first: a doctor who is given the care of this patient in this moment is not given the patient.
            $this->people->hold(Booking::query()->findOrFail($seen->booking_id, ['id', 'person_id'])->person_id);
            $seat = $this->seats->lock((string) $seen->duty_shift_id, $doctorId) ?? throw new BookingProblem('offer_expired');
            DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$seen->booking_id]);
            $booking = Booking::query()->findOrFail($seen->booking_id);
            $now = $this->clock->now();
            // The old state stands in the WHERE: whoever came first, the end of the seconds or the patient who left, has changed it.
            $taken = DB::selectOne(<<<'SQL'
                UPDATE queue_entries SET status = 'assigned', assigned_doctor_id = offered_doctor_id, assigned_at = ?::timestamptz,
                       assigned_how = CASE WHEN offered_by IS NULL THEN 'offer_accepted' ELSE 'supervisor' END,
                       offered_doctor_id = NULL, offer_expires_at = NULL, offered_by = NULL, attention_at = NULL, updated_at = ?::timestamptz
                 WHERE id = ? AND status = 'offered' AND offered_doctor_id = ?::uuid AND duty_shift_id = ?::uuid AND offer_expires_at > ?::timestamptz
                RETURNING assigned_how
                SQL, [PatientLine::text($now), PatientLine::text($now), $seen->id, $doctorId, $seat->shiftId, PatientLine::text($now)]);
            if ($taken === null) {
                $entry = QueueEntry::query()->findOrFail($seen->id);

                return $entry->status === QueueStatus::Assigned->value && $entry->assigned_doctor_id === $doctorId ? $booking->id : throw new BookingProblem('offer_expired');
            }
            // Asked again under the locks: suspended, switched off, or family of the patient since a minute.
            if (! $this->seats->mayTake(ShiftKind::InstantGp, $seat) || $this->notTheirs->of($booking, [$doctorId]) !== [] || ! $this->duty->markBusy($seat->id)) {
                throw new BookingProblem('offer_expired');
            }

            $label = BookingLabel::for($booking->person_id, $doctorId);
            $booking->forceFill(['doctor_id' => $doctorId, 'label' => $label])->transitionTo(BookingStatus::Assigned, $taken->assigned_how, $user);
            $this->giveDoctor->handle($booking->id, $doctorId, $seat->shiftId, $label);
            $this->audit->audit('booking.assigned', $booking, ['status' => BookingStatus::InQueue->value, 'doctor_id' => null],
                ['status' => $booking->status, 'doctor_id' => $doctorId, 'duty_shift_id' => $seat->shiftId, 'how' => $taken->assigned_how]);
            $this->notices->patient($booking, BookingNotices::QUEUE_DOCTOR_FOUND);
            $entryId = $seen->id;
            DB::afterCommit(static fn () => rescue(static function () use ($booking, $doctorId, $entryId): void {
                event(new QueueMoved($booking->id));
                event(new OfferChanged($doctorId, $entryId, isOpen: false));
            }));

            return $booking->id;
        }, 3);

        return Booking::query()->findOrFail($bookingId);
    }
}
