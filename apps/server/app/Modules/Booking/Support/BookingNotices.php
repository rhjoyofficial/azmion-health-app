<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NoticeRules;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Notify\NotifyChannel;
use App\Core\Time\Clock;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Doctors\Support\DoctorDisplayName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The notices about bookings (plan-WP-12 decision 49). No text holds a health word, the speciality, a price or a reason: a
 * doctor's name (only in the app), a date and a time, and a link that asks for the access again.
 *
 * They are written with the change that causes them, never by a rolled back one, and their SMS and mail leave after the commit
 * (plan-WP-15). Who gets them is worked out at that moment (PersonSide): `booked_by_user_id` may be a caregiver whose access has ended.
 */
final class BookingNotices
{
    public const string CONFIRMED = 'booking.confirmed';

    public const string PAID_TOO_LATE = 'booking.paid_too_late';

    public const string MOVED = 'booking.moved';

    public const string CANCELLED = 'booking.cancelled';

    public const string DOCTOR_CANNOT_COME = 'booking.doctor_cannot_come';

    public const string FOR_DOCTOR_NEW = 'booking.doctor_new';

    public const string FOR_DOCTOR_MOVED = 'booking.doctor_moved';

    public const string FOR_DOCTOR_CANCELLED = 'booking.doctor_cancelled';

    // The doctor could not come and did something about it (plan-WP-19 decision 19). A fixed sentence: the reason is told to nobody, it may
    // be the doctor's own illness. OUT_OFFER asks: another doctor is free at the same time and costs more.
    public const string OUT_CANCELLED = 'booking.out_cancelled';

    public const string OUT_PASSED = 'booking.out_passed';

    public const string OUT_OFFER = 'booking.out_offer';

    public const string OUT_MOVED = 'booking.out_moved';

    /** To the doctor who could not come: it is done. */
    public const string FOR_DOCTOR_GIVEN_AWAY = 'booking.doctor_given_away';

    public const string FOR_DOCTOR_MOVED_BY_US = 'booking.doctor_moved_by_us';

    /** To the office: this doctor could not come more often than the setting allows without a look. */
    public const string FOR_OFFICE_OFTEN_OUT = 'booking.office_doctor_often_out';

    /** To the office: a patient has to be called. */
    public const string FOR_OFFICE_DOCTOR_OUT = 'booking.office_doctor_out';

    // The line of "a doctor now": in the app only, the patient is looking at the page.
    public const string QUEUE_IN_LINE = 'booking.queue_in_line';

    public const string QUEUE_PAID_TOO_LATE = 'booking.queue_paid_too_late';

    public const string QUEUE_DOCTOR_FOUND = 'booking.queue_doctor_found';

    public const string QUEUE_NOBODY = 'booking.queue_nobody';

    public const string QUEUE_BACK_IN_LINE = 'booking.queue_back_in_line';

    public const string QUEUE_ENDED = 'booking.queue_ended';

    public const string NO_SHOW_PATIENT = 'booking.no_show_patient';

    public const string NO_SHOW_DOCTOR = 'booking.no_show_doctor';

    /** To the supervisor of the shift and the office, see alarm(). */
    public const string STAFF_NOBODY_THERE = 'staff.queue_nobody_there';

    public const string STAFF_NOBODY_LEFT = 'staff.queue_nobody_left';

    public const string STAFF_URGENT_NOBODY_LEFT = 'staff.queue_urgent_nobody_left';

    public const string STAFF_SILENT_DOCTOR = 'staff.queue_silent_doctor';

    public const string STAFF_DOCTOR_NO_SHOWS = 'staff.doctor_no_shows';

    public function __construct(
        private readonly Notifier $notifier,
        private readonly PersonSide $side,
        private readonly BookingAccess $access,
        private readonly DoctorDisplayName $doctors,
        private readonly Clock $clock,
    ) {}

    /**
     * To everybody on the patient's side who may see this booking, asked when it leaves: the notice names the doctor, so nobody gets
     * it from whom the consult is hidden. $at: the time the notice speaks of, when it is not the time of the booking now.
     */
    public function patient(Booking $booking, string $key, ?CarbonImmutable $at = null): void
    {
        $side = $this->side->userIds($booking->person_id, Scope::Bookings);
        $users = array_values(User::query()->whereIn('id', $side)->get()->reject(fn (User $one): bool => $this->access->isHiddenFrom($one, $booking))
            ->sortBy(fn (User $one): int|false => array_search($one->id, $side, true))->all());
        // What must arrive goes to all of them; of the rest one login gets the SMS, and nobody when nobody is chosen.
        $isForAll = NoticeRules::of($key)?->mustArrive === true;
        $texted = $isForAll ? null : self::whoIsTexted(DB::table('persons')->where('id', $booking->person_id)->value('user_id'), $booking->booked_by_user_id, array_column($users, 'id'));
        $this->tell($users, $booking, $key, $at, fn (User $one): bool => $isForAll || $one->id === $texted, $booking->person_id);
    }

    /** To the doctor of the booking. */
    public function doctor(Booking $booking, string $key, ?CarbonImmutable $at = null): void
    {
        $start = $at ?? $booking->scheduled_start;
        $isSoon = $start !== null && $start->lessThanOrEqualTo($this->clock->now()->addHours(NoticeRules::DOCTOR_SMS_HOURS));
        $this->tell(self::users(array_filter([self::loginOf($booking->doctor_id)])), $booking, $key, $at, fn (): bool => $isSoon);
    }

    /** To the doctor whom the booking had before it was given to another one. */
    public function formerDoctor(Booking $booking, string $doctorId, string $key): void
    {
        $this->tell(self::users(array_filter([self::loginOf($doctorId)])), $booking, $key, null, fn (): bool => false);
    }

    /** One line about a doctor who often cannot come, once in a month of the calendar, with the booking of today to begin at. */
    public function officeAboutDoctor(Booking $booking, string $doctorId): void
    {
        $login = self::loginOf($doctorId);
        $values = ['doctor' => $login === null ? '' : ($this->doctors->namesFor([$login])[$login] ?? '')];
        $month = DhakaTime::toDhaka($this->clock->now())->format('Y-m');
        foreach (self::users(self::officeLogins()) as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, self::FOR_OFFICE_OFTEN_OUT, $values, new NotificationLink('booking', $booking->id),
                once: implode(':', [self::FOR_OFFICE_OFTEN_OUT, $doctorId, $month, $user->id]), about: new MessageAbout('booking', $booking->id)));
        }
    }

    /** To the staff who may read the list of bookings and cancel one. */
    public function office(Booking $booking, string $key): void
    {
        $this->tell(self::users(self::officeLogins()), $booking, $key, null, fn (): bool => false);
    }

    /**
     * To the office and to these logins (the supervisors of the shift), in the app: something of the line needs a person. No name is in it.
     *
     * @param  list<string>  $alsoTo  user ids
     * @param  string  $once  what makes this alarm another one than the last; the login is added here
     * @param  array<string, int>  $values
     */
    public function alarm(string $key, array $alsoTo, NotificationLink $link, string $once, array $values = []): void
    {
        foreach (self::users([...self::officeLogins(), ...$alsoTo]) as $user) {
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify($user, $key, $values, $link, channels: [NotifyChannel::InApp], once: "{$key}:{$once}:{$user->id}"));
        }
    }

    /** @return list<string> the staff who may read the list of bookings and cancel one */
    private static function officeLogins(): array
    {
        return array_values(array_map(strval(...), DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', BookingPermissions::CHANGE))
            ->orderBy('u.id')->pluck('u.id')->all()));
    }

    /**
     * One SMS for a person (plan-WP-15 decision 8): their own login, else who booked, if they are still on the side, else a manager.
     *
     * @param  string|null  $ownLogin  the login of the person the booking is for
     * @param  string  $bookedBy  the login that booked it
     * @param  list<string>  $side  who hears of it, as PersonSide orders them
     * @return string|null null: nobody is there, so nobody gets an SMS
     */
    public static function whoIsTexted(?string $ownLogin, string $bookedBy, array $side): ?string
    {
        foreach ([$ownLogin, $bookedBy] as $first) {
            if ($first !== null && in_array($first, $side, true)) {
                return $first;
            }
        }

        return $side[0] ?? null;
    }

    /**
     * @param  list<User>  $users
     * @param  callable(User): bool  $isTexted
     */
    private function tell(array $users, Booking $booking, string $key, ?CarbonImmutable $at, callable $isTexted, ?string $personId = null): void
    {
        $values = $this->values($booking, $at);
        $link = new NotificationLink('booking', $booking->id);
        $start = $at ?? $booking->scheduled_start;
        foreach ($users as $user) {
            // What happened to the booking stands, whatever is wrong with the words of a notice.
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
                $user, $key, $values, $link, $personId,
                once: implode(':', [$key, $booking->id, $this->state($booking, $key, $start), $user->id]),
                // After the start only "cancelled" is still of use, and it says nothing of a time to come.
                validUntil: $start !== null && $start->greaterThan($this->clock->now()) ? $start : null,
                about: new MessageAbout('booking', $booking->id),
                withSms: $isTexted($user),
            ));
        }
    }

    /** What makes this event another one than the last with the same key: the start, and how often it came to that. */
    private function state(Booking $booking, string $key, ?CarbonImmutable $start): string
    {
        $times = match ($key) {
            self::MOVED, self::FOR_DOCTOR_MOVED, self::OUT_MOVED, self::OUT_PASSED, self::FOR_DOCTOR_GIVEN_AWAY, self::FOR_DOCTOR_MOVED_BY_US => (string) DB::table('booking_moves')->where('booking_id', $booking->id)->count(),
            // An offer that nobody answered may be followed by one of another doctor.
            self::OUT_OFFER => (string) DB::table('booking_interventions')->where('booking_id', $booking->id)->count(),
            self::DOCTOR_CANNOT_COME, self::FOR_OFFICE_DOCTOR_OUT => (string) $booking->doctor_out_since?->format('U.u'),
            // Found, gone and found again is news each time: every step of the booking has a row.
            self::QUEUE_IN_LINE, self::QUEUE_DOCTOR_FOUND, self::QUEUE_BACK_IN_LINE => (string) DB::table('booking_status_history')->where('booking_id', $booking->id)->count(),
            default => '',
        };

        return ($start?->getTimestamp() ?? 'none').'.'.$times;
    }

    /** @return array{doctor: string, date: string, time: string} */
    private function values(Booking $booking, ?CarbonImmutable $at): array
    {
        $login = self::loginOf($booking->doctor_id);
        $start = $at ?? $booking->scheduled_start;
        $local = $start === null ? null : DhakaTime::toDhaka($start);

        return [
            'doctor' => $login === null ? '' : ($this->doctors->namesFor([$login])[$login] ?? ''),
            'date' => $local === null ? '' : DateFormat::date($local),
            'time' => $local === null ? '' : DateFormat::time($local),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return list<User>
     */
    private static function users(array $ids): array
    {
        return array_values(User::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }

    private static function loginOf(?string $doctorId): ?string
    {
        return $doctorId === null ? null : DB::table('doctors')->where('id', $doctorId)->value('user_id');
    }
}
