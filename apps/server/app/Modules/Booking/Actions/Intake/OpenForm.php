<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Intake;

use App\Core\Auth\Contracts\StillSignedIn;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * May the form and the recording of this booking be changed now (plan-WP-12 decision 27)? The one place for the rule and for the
 * locks of the four writes.
 *
 * Until the consult begins. A held time that ran out counts as open: the words somebody was typing then are kept, and such a
 * booking may still be paid late.
 */
final class OpenForm
{
    private const array OPEN = [
        BookingStatus::PendingPayment, BookingStatus::Expired, BookingStatus::Confirmed, BookingStatus::InQueue, BookingStatus::Assigned,
    ];

    public function __construct(
        private readonly PersonGuard $guard,
        private readonly BookingAccess $access,
        private readonly StillSignedIn $signedIn,
        private readonly Clock $clock,
    ) {}

    public function isOpen(Booking $booking): bool
    {
        return in_array(BookingStatus::from($booking->status), self::OPEN, true)
            && ($booking->scheduled_start === null || $this->clock->now()->lessThan($booking->scheduled_start));
    }

    /**
     * The quick question before slow work (reading a sound file). hold() asks everything again.
     *
     * @throws BookingProblem intake_closed, form_not_agreed (409)
     * @throws NotFoundHttpException this login does not act for the person, or the booking is not theirs
     */
    public function ask(User $writer, string $personId, string $bookingId, string $field = 'form'): Booking
    {
        return $this->assertOpen($this->find($writer, $personId, $bookingId, $field), $field);
    }

    /**
     * Inside the transaction of a write: the person, the login, the booking, in the order of the module README. The row of the
     * person is written, so two saves for one person stand in a row, also at REPEATABLE READ.
     *
     * @throws BookingProblem intake_closed, form_not_agreed (409)
     * @throws NotFoundHttpException
     */
    public function hold(User $writer, string $personId, string $bookingId, string $field = 'form'): Booking
    {
        $this->guard->hold($personId);
        $this->signedIn->assert($writer->id);
        $id = $this->find($writer, $personId, $bookingId, $field)->id;

        return $this->assertOpen(Booking::query()->whereKey($id)->lockForUpdate()->firstOrFail(), $field);
    }

    /** First the 404 of a booking that is not theirs or is hidden, then whether the agreement of a caregiver names the form. */
    private function find(User $writer, string $personId, string $bookingId, string $field): Booking
    {
        $this->access->side($writer, $personId);
        $booking = $this->access->find($writer, $personId, $bookingId);
        try {
            $this->access->formSide($writer, $personId);
        } catch (BookingProblem $e) {
            // The words stand beside the control that was used.
            throw new BookingProblem($e->problem, field: $field);
        }

        return $booking;
    }

    private function assertOpen(Booking $booking, string $field): Booking
    {
        return $this->isOpen($booking) ? $booking : throw new BookingProblem('intake_closed', field: $field);
    }
}
