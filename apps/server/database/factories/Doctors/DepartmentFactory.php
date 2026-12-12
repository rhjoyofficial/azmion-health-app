<?php

declare(strict_types=1);

namespace Database\Factories\Doctors;

use App\Modules\Doctors\Models\Department;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
final class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = 'Sample department '.fake()->unique()->numerify('####');

        return [
            'name_en' => $name,
            'name_bn' => $name,
            'sort' => 1,
            'is_active' => true,
        ];
    }
}
