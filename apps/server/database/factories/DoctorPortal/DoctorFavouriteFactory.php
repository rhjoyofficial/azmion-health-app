<?php

declare(strict_types=1);

namespace Database\Factories\DoctorPortal;

use App\Modules\DoctorPortal\Models\DoctorFavourite;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Prescriptions\Models\Medicine;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a fresh doctor's favourite sample medicine, one tablet morning and night after food for five days.
 *
 * @extends Factory<DoctorFavourite>
 */
final class DoctorFavouriteFactory extends Factory
{
    protected $model = DoctorFavourite::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'medicine_id' => Medicine::factory(),
            'default_dose' => '1-0-1',
            'default_timing_kind' => 'after_food',
            'default_timing_minutes' => null,
            'default_dose_marks' => '1-0-1',
            'default_duration_days' => 5,
            'default_instructions_bn' => 'খাবারের পরে',
        ];
    }
}
