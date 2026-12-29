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

    public const string INTAKE_FILL = 'booking.intake.fill';

    public const string INTAKE_READ = 'booking.intake.read';

    public const string CONSENT = 'calls.consult_consent.give';

    public const string NO_SHOW_OVERRIDE = 'booking.no_shows.override';
}
