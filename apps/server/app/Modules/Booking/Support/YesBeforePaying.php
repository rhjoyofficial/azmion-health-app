<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Calls\Support\ConsultFacts;

/**
 * Whoever may say yes to the consult for this person says it before a payment STARTS (plan-WP-12 decision 25). The practice buttons
 * ask here, and so does the checkout of WP-13 before it opens a page of the payment service.
 *
 * Nobody asks here once money has come in: ConfirmBooking gives the consult without the yes, and it is asked for at the start of the
 * call. The same holds for a price of 0 and for a caregiver who may pay and may not say yes.
 */
final class YesBeforePaying
{
    /** The states in which a payment may still begin or bring the time back. The others have had their answer. */
    private const array PAYABLE = [BookingStatus::PendingPayment->value, BookingStatus::Expired->value];

    public function __construct(private readonly GiveConsultConsent $consent, private readonly ConsultFacts $consults) {}

    /** @return 'given'|'due'|'later' ConsentState: said, to be said by this viewer now, or said by the patient at the start of the call */
    public function state(User $viewer, string $personId, ?string $consentRecordId): string
    {
        return match (true) {
            $consentRecordId !== null => 'given',
            $this->consent->methodFor($viewer, $personId) !== null => 'due',
            default => 'later',
        };
    }

    /** @throws BookingProblem consult_consent_due (409) */
    public function assertGiven(User $payer, Booking $booking): void
    {
        if (in_array($booking->status, self::PAYABLE, true)
            && $this->state($payer, $booking->person_id, $this->consults->of($booking->id)['consentRecordId'] ?? null) === 'due') {
            throw new BookingProblem('consult_consent_due');
        }
    }
}
