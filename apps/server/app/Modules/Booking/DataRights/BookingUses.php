<?php

declare(strict_types=1);

namespace App\Modules\Booking\DataRights;

use App\Core\DataRights\HealthRecord\UsesHealthRecord;

/** A booking that waits for something keeps the record. One that was confirmed and forgotten does not: its time counts as an entry. */
final class BookingUses implements UsesHealthRecord
{
    public function uses(): array
    {
        return [['assist_sessions visits WHERE visits.person_id = persons.id', 'visits.created_at']];
    }

    public function open(): array
    {
        return [
            "bookings waits WHERE waits.person_id = persons.id AND (waits.status IN ('pending_payment', 'in_queue', 'assigned', 'in_call')
                OR (waits.refund_bp > 0 AND waits.refund_decided_at IS NOT NULL AND waits.refund_settled_at IS NULL))",
            "referrals sent JOIN consults sender ON sender.id = sent.from_consult_id WHERE sender.person_id = persons.id AND sent.status IN ('proposed', 'patient_consented')",
        ];
    }
}
