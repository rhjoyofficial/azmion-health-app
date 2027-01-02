<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** The permission keys of the booking module (`database/data/permission-matrix.php`, M04 and two of its neighbours). */
final class BookingPermissions
{
    public const string SEARCH = 'booking.doctors.search';

    public const string DANGER_CHECK = 'booking.danger_check.answer';

    public const string BOOK = 'booking.consults.book';

    public const string CHANGE = 'booking.bookings.change';

    /** The office list: name, phone, times, state and price; no form, no voice, no ticked sign (plan-WP-12 decision 46). */
    public const string READ_OFFICE = 'booking.bookings.read_office';

    /** The doctor cannot come: cancel, give to another doctor, another time (plan-WP-19 decision 14). Always with a reason. */
    public const string DOCTOR_OUT = 'booking.doctor_emergency.act';

    public const string INTAKE_FILL = 'booking.intake.fill';

    public const string INTAKE_READ = 'booking.intake.read';

    public const string CONSENT = 'calls.consult_consent.give';

    /** "A doctor now": join the line, see the place in it, leave it. */
    public const string QUEUE_JOIN = 'booking.queue.join';

    /** The duty doctor: the own offer and the own patient. */
    public const string QUEUE_READ_OWN = 'doctor_portal.queue.read_own';

    public const string OFFER_ANSWER = 'doctor_portal.offers.respond';

    /** The supervisor of the shift: the whole line and its three buttons, each with a reason. */
    public const string QUEUE_ASSIGN = 'doctor_portal.queue.assign';

    /** The doctor of a consult asks the patient to see another doctor (12c); the patient's side answers. */
    public const string REFERRAL_CREATE = 'booking.referrals.create';

    public const string REFERRAL_CONSENT = 'booking.referrals.consent';

    /** A health worker beside a patient (WP-24c): the look-up, the code and the sessions. */
    public const string HELP_LOOK_UP = 'accounts.assist.lookup_phone';

    public const string HELP_REGISTER = 'accounts.assist.register_patient';

    public const string NO_SHOW_OVERRIDE = 'booking.no_shows.override';
}
