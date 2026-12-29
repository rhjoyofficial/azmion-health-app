<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * What a cancel gives back (plan-WP-12 decision 29, CR-36), from the rules stored on the booking. The page asks it before the
 * button, the Action asks it again under the lock, so both say the same.
 *
 * - the doctor cannot come (Doctors\Support\CannotCome, asked by the caller): everything;
 * - the time stands where the doctor put it (DoctorsMove, plan-WP-19 decision 18): everything, until the start;
 * - at least `fullRefundHours` before the start: everything; later: `lateRefundBp`; in the last `lastHours`: nothing;
 * - a move must not wash away a late cancel: after a move by the patient that was itself made inside `fullRefundHours` before
 *   the old start, never more than the late share. A move because the doctor cannot come does not count.
 */
final class RefundRule
{
    /** @param  iterable<BookingMove>  $moves  every move of this booking */
    public static function patientCancels(Booking $booking, iterable $moves, CarbonImmutable $now, bool $doctorCannotCome): RefundShare
    {
        $moves = [...$moves];
        if ($doctorCannotCome || DoctorsMove::last($moves) !== null) {
            return new RefundShare(RefundShare::ALL, RefundReason::DoctorUnavailable);
        }
        $start = $booking->scheduled_start ?? throw new LogicException('an instant booking has no start: the queue has its own rule');
        $rules = RuleSnapshot::of($booking);

        $share = match (true) {
            $now->lessThanOrEqualTo($start->subHours($rules->fullRefundHours)) => RefundShare::ALL,
            $now->lessThanOrEqualTo($start->subHours($rules->lastHours)) => $rules->lateRefundBp,
            default => 0,
        };
        foreach ($moves as $move) {
            if ($move->cause === 'patient' && $move->moved_at->greaterThan($move->from_start->subHours($rules->fullRefundHours))) {
                $share = min($share, $rules->lateRefundBp);
            }
        }

        return new RefundShare($share, RefundReason::PatientCancel);
    }
}
