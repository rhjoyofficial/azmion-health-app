<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Permission>
 */
final class PermissionFactory extends Factory
{
    protected $model = Permission::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'test.'.fake()->unique()->lexify('????????'),
            'module' => 'M01',
            'description' => fake()->sentence(),
            'touches_health_data' => false,
        ];
    }
}
