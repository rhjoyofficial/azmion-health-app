<?php

declare(strict_types=1);

namespace App\Modules\Support\Reminders;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\Contracts\ReminderRound;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeKeys;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Booking\Support\BookingMoment;
use App\Modules\Booking\Support\BookingsToRemind;
use App\Modules\Booking\Support\BookingToRemind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The reminders before a booked consult (plan-WP-15 decision 12), one for each mark of `reminders.before_consult_minutes`. Nothing is
 * planned ahead: every minute the bookings themselves are asked which of them reach a mark now, so a consult that was moved or
 * cancelled needs nobody to think of its reminder.
 *
 * - A clock that stood still is made good for some minutes; after that a reminder would come at the wrong time and is left out.
 * - One key of NoticeKeys per booking, mark, start and number of moves says "its whole side was told". It is claimed in the
 *   transaction that writes the notices: a second clock waits for it, a worker that dies leaves none and the next minute tells
 *   them. Each login has its own key besides, so nobody hears it twice when the booking came back to its old time.
 * - A booking confirmed after the mark had passed gets no reminder for it: they have just booked.
 */
final class BookingReminders implements ReminderRound
{
    private const int DAY = 1440;

    /** The marks that have words of their own. Another one of the setting is told in the app alone, with the date and the time. */
    private const array KEYS = [self::DAY => 'booking.reminder_day', 60 => 'booking.reminder_hour', 10 => 'booking.reminder_soon'];

    private const string ANY_MARK = 'booking.reminder';

    /** So many minutes of a standstill are made good, and never more than half of the time the mark leaves. */
    private const int LATE_MINUTES = 15;

    /** The bookings of one transaction: a patient who cancels one of them waits until all are told, about 35 ms for each. */
    private const int AT_ONCE = 10;

    private const int JOB_SIZE = 50;

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly BookingsToRemind $bookings,
        private readonly NoticeKeys $keys,
        private readonly Notifier $notifier,
    ) {}

    public function handOut(): void
    {
        $now = $this->clock->now();
        foreach (array_unique($this->settings->list('reminders.before_consult_minutes')) as $mark) {
            $mark = (int) $mark;
            // The query compares whole seconds, isDue() the exact moment.
            $near = $this->bookings->starting($now->addMinutes($mark - self::late($mark)), $now->addMinutes($mark)->addSecond());
            $due = [];
            foreach ($near as $moment) {
                if (self::isDue($mark, $moment, $now)) {
                    $due[self::all($mark, $moment)] = $moment->id;
                }
            }
            $open = array_map(fn (string $once): string => $due[$once], $this->keys->untold(array_keys($due)));
            foreach (array_chunk($open, self::JOB_SIZE) as $some) {
                RemindOfBookings::dispatch($mark, $some);
            }
        }
    }

    /** @param  list<string>  $bookingIds */
    public function tell(int $mark, array $bookingIds): void
    {
        foreach (array_chunk($bookingIds, self::AT_ONCE) as $some) {
            DB::transaction(function () use ($mark, $some): void {
                foreach ($this->bookings->hold($some) as $booking) {
                    if (self::isDue($mark, $booking->moment, $this->clock->now())) {
                        $this->tellSide($mark, $booking);
                    }
                }
            }, 3);
        }
    }

    private function tellSide(int $mark, BookingToRemind $booking): void
    {
        $claimed = $this->keys->claim(self::all($mark, $booking->moment));
        if ($claimed === null) {
            return;
        }
        $isTold = true;
        foreach ($booking->users as $user) {
            // One login whose notice cannot be written keeps no other from theirs.
            $isTold = BesideTheChange::write(fn (): ?Notification => $this->notify($mark, $booking, $user)) && $isTold;
        }
        if (! $isTold) {
            // The next minute tries again, and the keys of the logins keep the others from hearing it twice.
            $this->keys->free($claimed);
        }
    }

    private function notify(int $mark, BookingToRemind $booking, User $user): ?Notification
    {
        $now = $this->clock->now();
        $start = $booking->moment->start;
        $local = DhakaTime::toDhaka($start);
        $key = self::KEYS[$mark] ?? self::ANY_MARK;
        // "Tomorrow" is wrong when a late clock has passed midnight.
        if ($mark === self::DAY && DhakaTime::date($start) !== DhakaTime::date($now->addDay())) {
            $key = self::ANY_MARK;
        }
        $state = $start->getTimestamp().($key === self::ANY_MARK ? ".{$mark}" : '');

        return $this->notifier->notify(
            $user, $key,
            [
                'doctor' => $booking->doctor, 'date' => DateFormat::date($local), 'time' => DateFormat::time($local),
                'minutes' => (int) ceil($now->diffInSeconds($start) / 60), ...($booking->lastHours === null ? [] : ['hours' => $booking->lastHours]),
            ],
            new NotificationLink('booking', $booking->moment->id), $booking->personId,
            // It has no rule for an SMS, and the Notifier would report that each time.
            channels: $key === self::ANY_MARK ? [NotifyChannel::InApp] : null,
            once: implode(':', [$key, $booking->moment->id, $state, $user->id]),
            validUntil: $start,
            about: new MessageAbout('booking', $booking->moment->id),
            withSms: $user->id === $booking->texted,
        );
    }

    private static function isDue(int $mark, BookingMoment $moment, CarbonImmutable $now): bool
    {
        $at = $moment->start->subMinutes($mark);

        return $at->lessThanOrEqualTo($now) && $at->greaterThan($now->subMinutes(self::late($mark))) && $moment->start->greaterThan($now)
            && ($moment->confirmedAt === null || $moment->confirmedAt->lessThan($at));
    }

    /** "Its whole side was told of this mark." */
    private static function all(int $mark, BookingMoment $moment): string
    {
        return self::ANY_MARK.":{$moment->id}:{$moment->start->getTimestamp()}.{$mark}.{$moment->moves}:all";
    }

    private static function late(int $mark): int
    {
        return min(self::LATE_MINUTES, intdiv($mark, 2));
    }
}
