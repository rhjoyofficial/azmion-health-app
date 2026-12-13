<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Referral;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: a doctor proposes a referral to a speciality. from_consult_id is a random uuid: the consults table and
 * its FK come in WP-04.
 *
 * @extends Factory<Referral>
 */
final class ReferralFactory extends Factory
{
    protected $model = Referral::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'from_consult_id' => fn (): string => (string) Str::uuid7(),
            'from_doctor_id' => Doctor::factory(),
            'kind' => 'referral',
            'to_doctor_id' => null,
            'to_speciality_id' => Speciality::factory(),
            'reason_enc' => 'Needs a cardiology review of the ECG',
            'consent_record_id' => null,
            'status' => 'proposed',
            'booking_id' => null,
        ];
    }
}
