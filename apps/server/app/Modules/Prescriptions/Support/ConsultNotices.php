<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Notify\BesideTheChange;
use App\Core\Notify\MessageAbout;
use App\Core\Notify\Models\Notification;
use App\Core\Notify\NotificationLink;
use App\Core\Notify\Notifier;
use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Models\Consult;
use Illuminate\Support\Facades\DB;

/**
 * The notices about the end of a consult (plan-WP-17 decisions 24 and 25, and "Interfaces"). No medicine, no illness and no reason ever
 * stands in one. They are written with the change that causes them; who gets them is worked out at that moment.
 */
final readonly class ConsultNotices
{
    /** To the patient's side, also by SMS: our office closed the consult and there is no prescription. */
    public const string CLOSED_FOR_DOCTOR = 'consult.closed_for_doctor';

    /** To the doctor, in the app: the call is over and nothing is signed or closed. */
    public const string NOT_SIGNED = 'consult.not_signed';

    public function __construct(private Notifier $notifier, private PersonSide $side, private BookingAccess $bookings) {}

    public function closedForDoctor(Consult $consult): void
    {
        $person = Person::query()->findOrFail($consult->person_id);
        $values = ['person' => $person->display_name, 'date' => self::day($consult)];
        $booking = Booking::query()->findOrFail($consult->booking_id);
        foreach (User::query()->whereIn('id', $this->side->userIds($consult->person_id, Scope::Bookings))->orderBy('id')->get() as $user) {
            // Whoever the booking is hidden from hears nothing of it.
            if ($this->bookings->isHiddenFrom($user, $booking)) {
                continue;
            }
            BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
                // The page of the booking shows the money and the way to a new one.
                $user, self::CLOSED_FOR_DOCTOR, $values, new NotificationLink('booking', $consult->booking_id), $consult->person_id,
                once: implode(':', [self::CLOSED_FOR_DOCTOR, $consult->id, $user->id]), about: new MessageAbout('consult', $consult->id), withSms: true,
            ));
        }
    }

    /** Once for each consult. */
    public function notSigned(Consult $consult): void
    {
        $user = User::query()->whereKey(DB::table('doctors')->where('id', $consult->doctor_id)->value('user_id'))->first();
        if ($user === null) {
            return;
        }
        BesideTheChange::write(fn (): ?Notification => $this->notifier->notify(
            $user, self::NOT_SIGNED, ['date' => self::day($consult), 'time' => self::time($consult)], new NotificationLink('consult', $consult->id),
            once: self::NOT_SIGNED.':'.$consult->id, about: new MessageAbout('consult', $consult->id), withSms: false,
        ));
    }

    private static function day(Consult $consult): string
    {
        return $consult->ended_at === null ? '' : DateFormat::date(DhakaTime::toDhaka($consult->ended_at));
    }

    private static function time(Consult $consult): string
    {
        return $consult->ended_at === null ? '' : DateFormat::time(DhakaTime::toDhaka($consult->ended_at));
    }
}
