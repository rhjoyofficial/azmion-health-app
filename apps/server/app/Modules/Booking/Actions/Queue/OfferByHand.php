<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Audit\AuditLogger;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The supervisor sends an offer to a doctor who is free (plan-WP-12 decision 40). The doctor still says yes or no. A doctor who said no
 * before may be asked again by hand. The seat is locked before the entry, as the runner does it (decision 38).
 */
final class OfferByHand
{
    public function __construct(
        private readonly DutyPost $post,
        private readonly DutySeats $seats,
        private readonly NotTheirDoctor $notTheirs,
        private readonly RunQueue $runner,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws BookingProblem own_money, doctor_not_free, not_their_doctor, not_waiting_any_more (409)
     * @throws NotFoundHttpException the login supervises no shift that runs, or there is no such entry
     * @throws AuthorizationException the login may not assign
     */
    public function handle(User $supervisor, string $entryId, string $doctorId, string $reason): void
    {
        $ownId = $this->post->supervising($supervisor);
        $entry = DutyPost::entry($entryId);
        $booking = Booking::query()->findOrFail($entry->booking_id);
        if ($this->notTheirs->of($booking, [$ownId]) !== []) {
            throw new BookingProblem('own_money', sentence: Words::get('duty_desk.errors.own_patient'));
        }

        try {
            DB::transaction(function () use ($supervisor, $entry, $booking, $doctorId, $reason): void {
                $shiftId = $this->post->free()[$doctorId] ?? throw new BookingProblem('doctor_not_free');
                $seat = $this->seats->lock($shiftId, $doctorId);
                // Read again under the lock of the seat: whoever offered to this doctor a moment ago had it.
                if ($seat === null || ! $this->seats->mayTake(ShiftKind::InstantGp, $seat) || in_array($doctorId, DutyPost::holding(), true)) {
                    throw new BookingProblem('doctor_not_free');
                }
                if ($this->notTheirs->of($booking, [$doctorId]) !== []) {
                    throw new BookingProblem('not_their_doctor');
                }
                if (! $this->runner->give($entry->id, $seat, $supervisor->id)) {
                    throw new BookingProblem('not_waiting_any_more');
                }
                $this->audit->audit('queue.offered_by_hand', $entry, [], ['offered_doctor_id' => $doctorId, 'duty_shift_id' => $seat->shiftId], $reason);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new BookingProblem('doctor_not_free');
        }
    }
}
