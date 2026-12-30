<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\LineEnd;
use App\Modules\Booking\Support\OwnOffer;
use App\Modules\Booking\Support\PatientLine;
use App\Modules\Calls\Actions\EndPracticeConsult;
use App\Modules\Payments\Gateway\GatewayBinding;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Practice: end" (plan-WP-12 decision 39): the consult was held, on a machine of ours only, behind the two locks of the practice bank.
 * WP-16 ends the consult at the end of the real call, through the same PatientLine::end() with LineEnd::held().
 */
final class FinishPatient
{
    public function __construct(
        private readonly GatewayBinding $practice,
        private readonly OwnOffer $offers,
        private readonly PatientLine $line,
        private readonly EndPracticeConsult $endConsult,
    ) {}

    /**
     * @throws BookingProblem not_waiting_any_more (409)
     * @throws NotFoundHttpException not a machine of ours, or not a patient of this doctor's shift
     * @throws AuthorizationException the login may not answer offers
     */
    public function handle(User $user, string $entryId): void
    {
        if (! $this->practice->practiceIsAllowed()) {
            throw new NotFoundHttpException;
        }
        Gate::forUser($user)->authorize(BookingPermissions::OFFER_ANSWER);
        [$doctorId, $seen] = $this->offers->open($user, $entryId);

        $this->line->end($seen->booking_id, function (Booking $booking, ?QueueEntry $entry) use ($user, $doctorId): ?LineEnd {
            $isTheirs = $entry?->assigned_doctor_id === $doctorId;
            if ($isTheirs && $entry->status === QueueStatus::Done->value) {
                return null;
            }
            if (! $isTheirs || $entry->status !== QueueStatus::Assigned->value || $booking->status !== BookingStatus::Assigned->value) {
                throw new BookingProblem('not_waiting_any_more');
            }
            $booking->transitionTo(BookingStatus::InCall, 'practice_call', $user);
            $this->endConsult->handle($booking->id);

            return LineEnd::held($user);
        });
    }
}
