<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorSpeciality;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DoctorSpeciality>
 */
final class DoctorSpecialityFactory extends Factory
{
    protected $model = DoctorSpeciality::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'doctor_id' => Doctor::factory(),
            'speciality_id' => Speciality::factory(),
            'is_primary' => true,
        ];
    }

    /** A second (not primary) speciality. */
    public function secondary(): static
    {
        return $this->state(fn (array $attributes) => ['is_primary' => false]);
    }
}
