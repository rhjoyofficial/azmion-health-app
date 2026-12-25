<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Office;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\CallList;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Called" on the call list (plan-WP-12 decision 31): who and when. The first call stays: a second press and a colleague who
 * presses at the same moment change nothing. It locks the booking alone and touches no slot.
 */
final class NoteCall
{
    public function __construct(private readonly CallList $calls, private readonly Clock $clock, private readonly AuditLogger $audit) {}

    /**
     * @throws BookingProblem called_not_needed (409): the doctor can come, or the booking has begun or is over
     * @throws NotFoundHttpException
     */
    public function handle(User $staff, string $bookingId): void
    {
        DB::transaction(function () use ($staff, $bookingId): void {
            $booking = Booking::query()->whereKey($bookingId)->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if ($this->calls->out([$booking]) === []) {
                throw new BookingProblem('called_not_needed');
            }
            if ($booking->doctor_out_called_at !== null) {
                return;
            }
            // Past the model on purpose: `updated_at` and the version stay, or the patient who follows our advice while we are on the
            // phone would be told that their page is old.
            DB::table('bookings')->where('id', $booking->id)->update(['doctor_out_called_at' => $this->clock->now(), 'doctor_out_called_by' => $staff->id]);
            $this->audit->audit('booking.office_called', $booking);
        }, 3);
    }
}
