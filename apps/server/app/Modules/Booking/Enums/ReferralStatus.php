<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** What stands in `referrals.status` (spec/02). What the patient sees of it is ReferralState. */
enum ReferralStatus: string
{
    case Proposed = 'proposed';
    case PatientConsented = 'patient_consented';
    case Booked = 'booked';
    case Declined = 'declined';
    case Expired = 'expired';

    /** The words of the two partial indexes, as they stand there: one open referral of a kind for each consult. */
    public const string OPEN_SQL = "referrals.status IN ('proposed','patient_consented')";
}
