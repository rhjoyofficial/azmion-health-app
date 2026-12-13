<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorQualification;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorQualification>
 */
final class DoctorQualificationFactory extends Factory
{
    protected $model = DoctorQualification::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'degree' => 'MBBS',
            'institute' => 'Sample Medical College',
            'year' => 2015,
            'sort' => 1,
        ];
    }
}
