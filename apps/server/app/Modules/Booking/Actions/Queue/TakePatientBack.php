<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingNotices;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DutyPost;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Booking\Support\RefundShare;
use Illuminate\Auth\Access\AuthorizationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The two decisions of the supervisor about a patient whose doctor said yes and nothing happened (plan-WP-12 decision 41). */
final class TakePatientBack
{
    public function __construct(
        private readonly DutyPost $post,
        private readonly PatientLine $line,
        private readonly NotTheirDoctor $notTheirs,
        private readonly StillSignedIn $signedIn,
        private readonly SettingsService $settings,
    ) {}

    /**
     * The patient stands in the line again, with the time already waited; the doctor is away.
     *
     * @throws BookingProblem not_waiting_any_more (409)
     * @throws NotFoundHttpException the login supervises no shift that runs, or there is no such entry
     * @throws AuthorizationException the login may not assign
     */
    public function intoTheLine(User $supervisor, string $entryId, string $reason): void
    {
        $this->post->supervising($supervisor);
        $entry = DutyPost::entry($entryId);
        if (! $this->line->backInLine($entry->booking_id, 'supervisor', $this->settings->int('queue.instant.accept_seconds'), $supervisor, $reason)) {
            throw new BookingProblem('not_waiting_any_more');
        }
    }

    /**
     * The consult did not take place: everything goes back. Money leaves, so nobody decides it for the own side, and the login is asked
     * again inside the transaction, as the cancel of the office does it.
     *
     * @throws BookingProblem own_money, not_waiting_any_more (409)
     * @throws NotFoundHttpException the login supervises no shift that runs, or there is no such entry
     * @throws AuthorizationException the login may not assign
     */
    public function notTakenPlace(User $supervisor, string $entryId, string $reason): void
    {
        $ownId = $this->post->supervising($supervisor);
        $entry = DutyPost::entry($entryId);
        $this->line->end($entry->booking_id, function (Booking $booking, ?QueueEntry $entry) use ($supervisor, $ownId, $reason): LineEnd {
            if ($entry?->status !== QueueStatus::Assigned->value || $booking->status !== BookingStatus::Assigned->value) {
                throw new BookingProblem('not_waiting_any_more');
            }
            if ($this->notTheirs->of($booking, [$ownId]) !== []) {
                throw new BookingProblem('own_money', sentence: Words::get('duty_desk.errors.own_patient'));
            }

            return new LineEnd(BookingStatus::Cancelled, QueueStatus::Left, RefundReason::OfficeCancel->value, new RefundShare(RefundShare::ALL, RefundReason::OfficeCancel),
                $supervisor, $reason, notice: BookingNotices::QUEUE_ENDED);
        }, fn () => $this->signedIn->assert($supervisor->id));
    }
}
