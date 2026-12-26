<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingKind;
use LogicException;

/**
 * Which price a kind of booking pays, and what it needs to be sold at all (plan-WP-12 decision 19, D14 of 19 Dec 2026). The
 * browser never names a kind that sets a price: the route for a time sells `scheduled`, the route of the queue `instant`.
 */
final class BookingKindRule
{
    /** @return 'scheduled'|'instant'|'follow_up'|'report_followup' the value of `fee_schedules.booking_kind` that is asked */
    public static function feeKind(BookingKind $kind): string
    {
        return match ($kind) {
            BookingKind::Scheduled, BookingKind::Referral => 'scheduled',
            BookingKind::AlertFollowup, BookingKind::FollowUp => 'follow_up',
            BookingKind::ReportFollowup => 'report_followup',
            BookingKind::Instant => 'instant',
        };
    }

    /** @throws LogicException a kind that needs a right came without it, or with the right to another kind: a bug, never an input */
    public static function assertMayBeSold(BookingKind $kind, ?KindProof $proof): void
    {
        $isOpenToAll = in_array($kind, [BookingKind::Scheduled, BookingKind::Instant], true);
        if ($isOpenToAll ? $proof !== null : $proof?->kind !== $kind) {
            throw new LogicException("a booking of kind {$kind->value} needs the proof of its own right and no other");
        }
    }
}
