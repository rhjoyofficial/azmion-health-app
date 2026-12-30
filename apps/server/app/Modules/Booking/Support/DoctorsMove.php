<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Models\BookingMove;

/**
 * Does the time of this booking stand where the DOCTOR put it (plan-WP-19 decision 18)? Then the patient has not chosen it: everything goes
 * back until the start, and a new choice does not count as one of their moves. The last move says it: once the patient has moved by
 * themselves, the usual rules count again.
 */
final class DoctorsMove
{
    public const string MOVED = 'doctor_moved';

    public const string PASSED = 'doctor_passed';

    /**
     * The doctor chose the time and the patient's side never said that it fits.
     *
     * @param  iterable<BookingMove>  $moves  every move of one booking
     */
    public static function isUnanswered(iterable $moves): bool
    {
        $last = self::last($moves);

        return $last?->cause === self::MOVED && $last->agreed_at === null;
    }

    /** @param  iterable<BookingMove>  $moves  every move of one booking */
    public static function last(iterable $moves): ?BookingMove
    {
        $last = null;
        foreach ($moves as $move) {
            if ($last === null || [$move->moved_at, $move->id] > [$last->moved_at, $last->id]) {
                $last = $move;
            }
        }

        return $last !== null && in_array($last->cause, [self::MOVED, self::PASSED], true) ? $last : null;
    }
}
