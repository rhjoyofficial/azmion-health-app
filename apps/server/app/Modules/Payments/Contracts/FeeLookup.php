<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use Carbon\CarbonImmutable;

/**
 * The one reader of consult prices (plan-WP-11 decision 27, Interfaces with WP-12): the doctor's own price, else the
 * price of the speciality. Null means there is no price, so the consult must not be offered. Ask with the instant the
 * booking is made, never with the start of the slot: a price may be dated in the future.
 */
interface FeeLookup
{
    /**
     * @param  string  $bookingKind  a value of `fee_schedules.booking_kind`
     * @param  string  $mode  `video` or `audio`
     */
    public function for(string $doctorId, string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote;

    /**
     * The price of the speciality alone, for a consult that is paid before its doctor is known ("a doctor now", plan-WP-12 decision
     * 37). A price that belongs to one doctor is never answered here.
     *
     * @param  string  $bookingKind  a value of `fee_schedules.booking_kind`
     * @param  string  $mode  `video` or `audio`
     */
    public function forSpeciality(string $specialityId, string $bookingKind, string $mode, CarbonImmutable $at): ?FeeQuote;

    /**
     * Does the speciality itself have a price for one of these ways to talk at this moment? For a button that only asks whether something
     * is sold; what it costs is asked with forSpeciality().
     *
     * @param  list<string>  $modes
     */
    public function hasPrice(string $specialityId, string $bookingKind, array $modes, CarbonImmutable $at): bool;
}
