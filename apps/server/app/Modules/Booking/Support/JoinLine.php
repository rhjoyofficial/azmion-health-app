<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Jobs\TickInstantQueueJob;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutySeats;
use Illuminate\Support\Facades\DB;

/** The place of a paid instant booking in the line. ConfirmBooking asks and writes here, inside its transaction, with the person locked. */
final class JoinLine
{
    public function __construct(
        private readonly DutySeats $seats,
        private readonly WaitEstimate $wait,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** A shift runs, and the person is in no other line. Whether a doctor is there at this second is not asked: the wait has its end. */
    public function isPossible(Booking $booking): bool
    {
        return $this->seats->runningShifts(ShiftKind::InstantGp) !== []
            && ! Booking::query()->where('person_id', $booking->person_id)->where('kind', BookingKind::Instant->value)->whereKeyNot($booking->id)
                ->whereIn('status', [BookingStatus::PendingPayment->value, BookingStatus::InQueue->value, BookingStatus::Assigned->value, BookingStatus::InCall->value])->exists();
    }

    /** The priority comes from the check that is stored on the booking, never from the browser. */
    public function add(Booking $booking): void
    {
        $now = $this->clock->now();
        $isUrgent = $booking->danger_check_id !== null
            && DB::table('danger_sign_checks')->where('id', $booking->danger_check_id)->where('outcome', '<>', 'clear')->exists();
        $priority = $isUrgent ? InstantDesk::DANGER : 0;
        QueueEntry::query()->create([
            'booking_id' => $booking->id,
            'speciality_id' => $booking->speciality_id,
            'entered_at' => $now,
            'priority' => $priority,
            'status' => QueueStatus::Waiting->value,
            'declined_doctor_ids' => [],
            'max_wait_until' => $now->addMinutes($this->settings->int('queue.instant.max_wait_minutes')),
            'estimated_wait_s' => 60 * $this->wait->minutes($this->wait->aheadOfNew($priority), count($this->seats->present(ShiftKind::InstantGp))),
        ]);
        $bookingId = $booking->id;
        DB::afterCommit(static function () use ($bookingId): void {
            rescue(static fn () => event(new QueueMoved($bookingId)));
            TickInstantQueueJob::dispatch();
        });
    }
}
