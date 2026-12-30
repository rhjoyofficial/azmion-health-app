<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\ReferralStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\Referral;

/** A booking was confirmed: the referral it came from is booked. Inside the transaction of the confirmation, under the lock of the person. */
final class BookedReferral
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function confirmed(Booking $booking): void
    {
        $referral = $booking->kind !== BookingKind::Referral->value ? null
            : Referral::query()->where('booking_id', $booking->id)->where('status', ReferralStatus::PatientConsented->value)->lockForUpdate()->first();
        if ($referral === null) {
            return;
        }
        $referral->forceFill(['status' => ReferralStatus::Booked->value])->save();
        $this->audit->audit('referral.booked', $referral, ['status' => ReferralStatus::PatientConsented->value], ['status' => $referral->status, 'booking_id' => $booking->id]);
    }
}
