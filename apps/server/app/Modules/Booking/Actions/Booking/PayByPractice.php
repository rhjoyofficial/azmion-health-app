<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Models\User;
use App\Modules\Booking\Contracts\PaymentDoor;
use App\Modules\Booking\Defaults\PracticePayments;
use App\Modules\Booking\Enums\ConfirmAnswer;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\PaidBy;
use App\Modules\Booking\Support\YesBeforePaying;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Practice: paid" (plan-WP-12 decision 23). It works only while the door in use is the practice one and that door is open, so
 * it is shut on a real website, and shut everywhere from the day WP-13 binds its checkout.
 */
final class PayByPractice
{
    public function __construct(
        private readonly PaymentDoor $door,
        private readonly BookingAccess $access,
        private readonly YesBeforePaying $yes,
        private readonly ConfirmBooking $confirm,
    ) {}

    /**
     * @throws BookingProblem payments_not_open, consult_consent_due, practice_failed (409)
     * @throws NotFoundHttpException this login does not act for the person, or the booking is not theirs
     */
    public function handle(User $payer, string $personId, string $bookingId, bool $paid): ConfirmAnswer
    {
        $this->access->side($payer, $personId);
        $booking = $this->access->find($payer, $personId, $bookingId);
        if (! $this->door instanceof PracticePayments || ! $this->door->isOpen()) {
            throw new BookingProblem('payments_not_open');
        }
        $this->yes->assertGiven($payer, $booking);
        if (! $paid) {
            // A payment that failed changes nothing: the hold runs on and the patient tries again.
            throw new BookingProblem('practice_failed');
        }

        return $this->confirm->handle($booking->id, PaidBy::practice(), $payer);
    }
}
