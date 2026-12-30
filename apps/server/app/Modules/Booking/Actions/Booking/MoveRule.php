<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Booking\Support\DoctorsMove;
use App\Modules\Booking\Support\RuleSnapshot;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * May a confirmed booking be moved now (plan-WP-12 decision 28), from the rules it was sold with? The page asks it for its button, the
 * Action asks it again under the locks, so both say the same.
 *
 * The same holds while the time stands where the doctor put it and the patient has not said that it fits (plan-WP-19 decision 18).
 *
 * While the doctor cannot come (Doctors\Support\CannotCome, asked by the caller) a move does not count and has no hour limit but the
 * start. Otherwise: `maxMoves` moves by the patient, until `lastHours` before the start.
 */
final readonly class MoveRule
{
    private function __construct(
        /** What `booking_moves.cause` says of a move made now. */
        public string $cause,
        /** The code of booking_errors, or null: it may be moved. */
        public ?string $refusal,
        /** How many are left, and until when; both null while the doctor cannot come. */
        public ?int $movesLeft,
        public ?CarbonImmutable $until,
    ) {}

    /** @param  iterable<BookingMove>  $moves  every move of this booking */
    public static function now(Booking $booking, iterable $moves, CarbonImmutable $now, bool $doctorCannotCome): self
    {
        $start = $booking->scheduled_start ?? throw new LogicException('an instant booking has no time to move');
        $tooLate = $now->greaterThanOrEqualTo($start) ? 'too_late_to_move' : null;
        $moves = [...$moves];
        $byDoctor = DoctorsMove::last($moves);
        if ($doctorCannotCome || ($byDoctor !== null && $byDoctor->agreed_at === null)) {
            return new self('doctor_out', $tooLate, null, null);
        }
        $rules = RuleSnapshot::of($booking);
        $left = $rules->maxMoves;
        foreach ($moves as $move) {
            $left -= $move->cause === 'patient' ? 1 : 0;
        }
        $until = $start->subHours($rules->lastHours);

        return new self('patient', $tooLate ?? match (true) {
            $now->greaterThan($until) => 'too_late_to_move',
            $left <= 0 => 'no_moves_left',
            default => null,
        }, max(0, $left), $until);
    }
}
