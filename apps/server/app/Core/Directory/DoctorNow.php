<?php

declare(strict_types=1);

namespace App\Core\Directory;

/**
 * Is "a doctor now" sold at all? The website asks before it shows its button (plan-WP-10, lead decision K6; plan-WP-12). The Booking
 * module binds the answer; Core binds NoDoctorNow with bindIf, so a build without it offers nothing.
 */
interface DoctorNow
{
    /** A price of the speciality counts at this moment and consults can be paid. Whether a shift runs is said by the page itself. */
    public function isOffered(): bool;
}
