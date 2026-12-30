<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Referrals;

use App\Models\User;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\ReferralState;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\Referral;
use App\Modules\Booking\Support\BookedReferral;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\KindProof;
use App\Modules\Booking\Support\ReferralAccess;
use App\Modules\Booking\Support\ReferralStates;
use App\Modules\Booking\Support\ReferralTargets;
use App\Modules\Booking\Support\TimeOrder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Books the time a patient picked after their yes (plan-WP-12 decisions 19 and 43). It is BookConsult with the right to the kind
 * `referral`, at the price of a normal consult; around it stand the two questions of the referral, in the same transaction.
 */
final class BookReferral
{
    /** More open referrals than this one person never has; the page asks for the newest that fits. */
    private const int AT_MOST = 50;

    public function __construct(
        private readonly ReferralAccess $access,
        private readonly ReferralStates $states,
        private readonly ReferralTargets $targets,
        private readonly BookConsult $book,
        private readonly BookedReferral $booked,
    ) {}

    /**
     * @throws BookingProblem referral_closed, referral_other_doctor (409), and everything BookConsult refuses
     * @throws NotFoundHttpException this login does not manage the person, or the referral is not theirs
     */
    public function handle(User $booker, string $personId, string $referralId, TimeOrder $order): Booking
    {
        return DB::transaction(function () use ($booker, $personId, $referralId, $order): Booking {
            $referral = $this->access->lock($booker, $personId, $referralId);
            if ($this->states->of($referral) !== ReferralState::Agreed) {
                throw new BookingProblem('referral_closed');
            }
            $booking = $this->book->handle($booker, $personId, new TimeOrder(
                $order->slotId, $order->mode, $order->feeShownTaka, $order->dangerCheckId, BookingKind::Referral, KindProof::referral($referral->from_consult_id), $order->assist,
            ));
            // Whose time it is, only the slot says, and that is read under its lock. A no lets it go again with the transaction.
            if (! $this->targets->fits($referral, (string) $booking->doctor_id)) {
                throw new BookingProblem('referral_other_doctor', field: 'slot');
            }
            $referral->forceFill(['booking_id' => $booking->id])->save();
            if ($booking->status === BookingStatus::Confirmed->value) {
                $this->booked->confirmed($booking);
            }

            return $booking;
        }, 3);
    }

    /** The referral this person agreed to and has not booked, that leads to this doctor; the newest of several. */
    public function waitingFor(string $personId, string $doctorId): ?Referral
    {
        $agreed = array_values($this->access->of($personId)->whereIn('status', [ReferralStatus::PatientConsented->value, ReferralStatus::Booked->value])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::AT_MOST)->get()->all());
        $states = $this->states->ofMany($agreed);

        return array_find($agreed, fn (Referral $one): bool => $states[$one->id] === ReferralState::Agreed && $this->targets->fits($one, $doctorId));
    }
}
