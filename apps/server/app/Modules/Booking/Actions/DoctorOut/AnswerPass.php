<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\DoctorOut;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Jobs\TellPatientsDoctorIsOutJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DoctorOutOrder;
use App\Modules\Booking\Support\OpenOffer;
use App\Modules\Booking\Support\ShownConsent;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\DoctorPortal\Support\Interventions;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Support\StartedPayment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The patient's side answers the offer of a dearer doctor (plan-WP-19 decision 17). Yes needs the scopes `bookings` and `payments`: whoever
 * says it, pays. The yes to the consult is given in the same step by whoever may say it, because the new doctor is another one than the
 * old yes meant (ConsentHolds).
 *
 * - "I pay now": the booking moves when the money is there (PassDesk::accept(), called by the checkout), or at once when the wallet pays all;
 * - "I pay later": the booking moves now and the rest is a due;
 * - no: the held time is free again, and the patient is where 12a leaves whoever's doctor cannot come: another time, or all money back.
 */
final class AnswerPass
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly Interventions $interventions,
        private readonly PassDeals $deals,
        private readonly PassMoney $money,
        private readonly OpenOffer $offers,
        private readonly ConsultFacts $consults,
        private readonly GiveConsultConsent $consent,
    ) {}

    /**
     * Outside of a transaction: the bank is asked for its page.
     *
     * @param  int  $shownTaka  what the page said is left to pay by card or bKash
     *
     * @throws BookingProblem offer_over, consult_consent_due (409)
     */
    public function payNow(User $payer, string $personId, string $bookingId, string $offerId, ?ShownConsent $consent, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false): StartedPayment
    {
        $offer = $this->offer($payer, $personId, $bookingId, $offerId);
        if ($this->deals->find($offer->id)?->isOffered !== true) {
            // Before the bank page opens: nobody pays for nothing. What is over ends now and not with the next minute.
            $this->lapse($offer->id);
            throw new BookingProblem('offer_over');
        }
        $this->sayYes($payer, $personId, $offer, $consent);

        return $this->money->pay($offer->id, $payer, $useWallet, $shownTaka, $insteadOfAnother);
    }

    /** @throws BookingProblem offer_over, consult_consent_due (409) */
    public function payLater(User $payer, string $personId, string $bookingId, string $offerId, ?ShownConsent $consent): void
    {
        try {
            $this->owe($payer, $personId, $bookingId, $offerId, $consent);
        } catch (BookingProblem $no) {
            if ($no->problem === 'offer_over') {
                // The refusal took everything back; the end of the offer is a step of its own.
                $this->lapse($offerId);
            }
            throw $no;
        }
    }

    private function owe(User $payer, string $personId, string $bookingId, string $offerId, ?ShownConsent $consent): void
    {
        DB::transaction(function () use ($payer, $personId, $bookingId, $offerId, $consent): void {
            $this->deals->lock($this->offer($payer, $personId, $bookingId, $offerId)->id, $payer);
            // Asked again under the locks: a right that ended a moment ago says yes to nothing.
            $offer = $this->offer($payer, $personId, $bookingId, $offerId);
            if ($offer->decision === Intervention::ACCEPTED && $this->isLast($offer)) {
                return; // The second tap.
            }
            if ($this->deals->find($offer->id)?->isOffered !== true) {
                throw new BookingProblem('offer_over');
            }
            $this->sayYes($payer, $personId, $offer, $consent);
            if (! $this->deals->accept($offer->id)) {
                throw new BookingProblem('offer_over');
            }
            $this->money->settle($offer->id, $payer);
        }, 3);
    }

    /** Everybody of the side may say no: it costs nothing. */
    public function decline(User $user, string $personId, string $bookingId, string $offerId): void
    {
        DB::transaction(function () use ($user, $personId, $bookingId, $offerId): void {
            $this->deals->lock($this->named($user, $personId, $bookingId, $offerId)->id, $user);
            $offer = $this->named($user, $personId, $bookingId, $offerId);
            if ($offer->decision === Intervention::DECLINED && $this->isLast($offer)) {
                return;
            }
            if (! $offer->isPending()) {
                throw new BookingProblem('offer_over');
            }
            $this->over($offer, Intervention::DECLINED, $user);
        }, 3);
    }

    /** Nobody answered in time, or the new doctor is on the patient's side by now (PassOfferLapseJob). A yes or a no that came first stands. */
    public function lapse(string $offerId): void
    {
        DB::transaction(function () use ($offerId): void {
            $this->deals->lock($offerId);
            $offer = $this->interventions->find($offerId);
            if ($offer?->isPending() === true && $this->deals->find($offerId)?->isOffered === false) {
                $this->over($offer, Intervention::LAPSED, null);
            }
        }, 3);
    }

    /** @param  Intervention::DECLINED|Intervention::LAPSED  $decision */
    private function over(Intervention $offer, string $decision, ?User $by): void
    {
        $booking = Booking::query()->findOrFail($offer->bookingId);
        $this->offers->end($booking, $decision, $by, $offer->newSlotId);
        $slotId = $booking->slot_id;
        if ($slotId !== null) {
            // Until now the patient had one question. Now they hear that they choose another time or get their money back.
            DB::afterCommit(static fn () => TellPatientsDoctorIsOutJob::dispatch([$slotId]));
        }
    }

    /** The offer of this booking, for a login that may pay for it; every no is the 404 of an unknown id. */
    private function offer(User $payer, string $personId, string $bookingId, string $offerId): Intervention
    {
        $offer = $this->named($payer, $personId, $bookingId, $offerId);

        return $this->deals->mayDecide($payer, $offer->id) ? $offer : throw new NotFoundHttpException;
    }

    /** An offer that was made for this booking, also one that is over: then whoever answers hears that it is over. */
    private function named(User $user, string $personId, string $bookingId, string $offerId): Intervention
    {
        $this->access->side($user, $personId);
        $booking = $this->access->find($user, $personId, $bookingId);
        $offer = Str::isUuid($offerId) ? $this->interventions->find(strtolower($offerId)) : null;

        return $offer !== null && $offer->bookingId === $booking->id && $offer->action === DoctorOutOrder::PASS && $offer->decision !== Intervention::NOT_NEEDED
            ? $offer : throw new NotFoundHttpException;
    }

    /** Has the doctor done nothing since? An old "yes" is no second tap when the consult was cancelled after it. */
    private function isLast(Intervention $offer): bool
    {
        return $this->interventions->lastOf($offer->bookingId)?->id === $offer->id;
    }

    private function sayYes(User $giver, string $personId, Intervention $offer, ?ShownConsent $consent): void
    {
        // Somebody who may book and pay but not say this yes: the patient says it on the way into the call.
        if ($this->consent->methodFor($giver, $personId) === null) {
            return;
        }
        if ($consent === null) {
            throw new BookingProblem('consult_consent_due');
        }
        $consult = $this->consults->of($offer->bookingId) ?? throw new NotFoundHttpException;
        $this->consent->handle($giver, $personId, $consult['id'], $consent->version, $consent->locale);
    }
}
