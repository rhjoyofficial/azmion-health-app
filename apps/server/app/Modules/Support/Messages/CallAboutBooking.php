<?php

declare(strict_types=1);

namespace App\Modules\Support\Messages;

use App\Core\Notify\Contracts\CallsInstead;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\MessageLog;
use App\Core\Notify\SmsByNotice;
use App\Core\People\Contracts\SwitchedOffPeople;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Support\Actions\Tasks\OpenSupportTask;
use App\Modules\Support\Enums\TaskKind;
use App\Modules\Support\Support\OpenHours;
use Carbon\CarbonImmutable;

/**
 * News of a booking that reached nobody of the patient's side by SMS, or whose SMS the office has switched off: the booking comes onto
 * the call list (plan-WP-15 decision 7 and the note of 27 Dec). One task for a booking; the next news opens it again.
 *
 * Only where a call is of use: the consult is still to come or was cancelled before its start, and the last change was not made by the
 * patient's side. Whom to call is asked when the list is opened, so nobody who has left the family is called.
 */
final class CallAboutBooking implements CallsInstead
{
    public function __construct(
        private readonly OpenSupportTask $tasks,
        private readonly OpenHours $hours,
        private readonly SwitchedOffPeople $people,
        private readonly Clock $clock,
    ) {}

    public function call(MessageLog $row): void
    {
        $booking = Booking::query()->find($row->about_id);
        $since = $booking === null ? null : $this->changedByUs($booking, $row);
        if ($booking === null || $since === null || $this->isReached($booking, $since) || $this->people->isOff($booking->person_id)) {
            return;
        }
        $now = $this->clock->now();
        $due = $this->hours->nextStart();
        $start = $booking->scheduled_start;
        $this->tasks->for(TaskKind::Undelivered, new MessageAbout('booking', $booking->id), $booking->person_id,
            $start !== null && $start->lt($due) ? $now : $due, bookingId: $booking->id, again: true);
    }

    /** When the news of now came about, when the office, a doctor or the system made it and a call is of use. */
    private function changedByUs(Booking $booking, MessageLog $row): ?CarbonImmutable
    {
        $start = $booking->scheduled_start;
        if ($booking->status === BookingStatus::Cancelled->value) {
            return $booking->cancelled_at !== null && ($start === null || $booking->cancelled_at->lt($start)) && ! self::isOfTheirSide($booking->cancelled_by)
                ? $booking->cancelled_at : null;
        }
        if (! in_array($booking->status, BookingStatus::PAID_AHEAD, true) || $start === null || $start->lte($this->clock->now())) {
            return null;
        }
        if ($booking->doctor_out_since !== null) {
            // It stands on the list of the bookings already, with its own "called"; a failed SMS is the news here.
            return $booking->doctor_out_called_at === null && $row->reason !== SmsByNotice::OFF ? $booking->doctor_out_since : null;
        }
        $move = $booking->moves()->orderByDesc('moved_at')->orderByDesc('id')->first();

        return $move !== null && ! self::isOfTheirSide($move->moved_by) ? $move->moved_at : null;
    }

    private static function isOfTheirSide(?string $userId): bool
    {
        return $userId !== null && User::query()->whereKey($userId)->value('account_kind') === 'patient';
    }

    /** One of them has it. `logged` is a developer PC, where nothing leaves. */
    private function isReached(Booking $booking, CarbonImmutable $since): bool
    {
        return MessageLog::query()->where('must_arrive', true)->where('about_type', 'booking')->where('about_id', $booking->id)
            ->where('created_at', '>=', $since->format('Y-m-d H:i:s.uP'))->whereIn('status', ['sent', 'delivered', 'logged'])->exists();
    }
}
