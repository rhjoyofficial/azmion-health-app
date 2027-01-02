<?php

declare(strict_types=1);

namespace Database\Factories\Booking;

use App\Modules\Booking\Models\Referral;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\Speciality;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a doctor proposes a referral to a speciality, from a real consult.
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
            'from_consult_id' => Consult::factory(),
            'from_doctor_id' => Doctor::factory(),
            'kind' => 'referral',
            'to_doctor_id' => null,
            'to_speciality_id' => Speciality::factory(),
            'reason_enc' => 'Needs a cardiology review of the ECG',
            'consent_record_id' => null,
            'status' => 'proposed',
            'booking_id' => null,
            'expires_at' => CarbonImmutable::now()->addDays(30),
        ];
    }
}
