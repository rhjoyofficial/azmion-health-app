<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Department;
use App\Modules\Doctors\Models\Speciality;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Speciality>
 */
final class SpecialityFactory extends Factory
{
    protected $model = Speciality::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $number = fake()->unique()->numerify('####');

        return [
            'department_id' => Department::factory(),
            'slug' => 'sample-speciality-'.$number,
            'name_en' => 'Sample speciality '.$number,
            'name_bn' => 'Sample speciality '.$number,
            'is_gp' => false,
            'sort' => 1,
            'is_active' => true,
        ];
    }

    /** General practice: the instant queue. */
    public function gp(): static
    {
        return $this->state(fn (array $attributes) => ['is_gp' => true]);
    }
}
