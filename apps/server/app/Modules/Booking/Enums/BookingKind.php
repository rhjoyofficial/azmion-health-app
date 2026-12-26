<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** `bookings.kind`. Support\BookingKindRule says which price a kind has and which proof it needs (plan-WP-12 decision 19). */
enum BookingKind: string
{
    case Scheduled = 'scheduled';
    case Instant = 'instant';
    case FollowUp = 'follow_up';
    /** Not sold any more: a report after a consult is sent free and answered in writing (WP-17 decision 39). The word stays in the database. */
    case ReportFollowup = 'report_followup';
    case Referral = 'referral';
    case AlertFollowup = 'alert_followup';

    /** Only these two may have no time (bookings_kind_slot_check). */
    public function needsSlot(): bool
    {
        return ! in_array($this, [self::Instant, self::AlertFollowup], true);
    }
}
