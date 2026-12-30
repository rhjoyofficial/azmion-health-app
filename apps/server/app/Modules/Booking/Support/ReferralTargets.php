<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Booking\Models\Referral;
use App\Modules\Doctors\Support\SpecialityDoctors;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;

/** To whom a referral leads: one doctor, or any doctor of a speciality, and never back to the doctor who asked (plan-WP-12 decision 43). */
final class ReferralTargets
{
    public function __construct(private readonly PublicDoctorDirectory $doctors) {}

    public function fits(Referral $referral, string $doctorId): bool
    {
        return $doctorId !== $referral->from_doctor_id
            && ($referral->to_doctor_id === null
                ? in_array($doctorId, SpecialityDoctors::ids((string) $referral->to_speciality_id), true)
                : $referral->to_doctor_id === $doctorId);
    }

    /** Can it still be booked: is the doctor on the website, is the speciality offered? */
    public function isThere(Referral $referral): bool
    {
        return $referral->to_doctor_id === null ? SpecialityDoctors::isOffered((string) $referral->to_speciality_id) : $this->isListed($referral->to_doctor_id);
    }

    public function isListed(string $doctorId): bool
    {
        return Str::isUuid($doctorId) && $this->doctors->find($doctorId, App::getLocale()) !== null;
    }
}
