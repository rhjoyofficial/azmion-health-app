<?php

declare(strict_types=1);

namespace Database\Factories\Foundation;

use App\Modules\Foundation\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
final class RoleFactory extends Factory
{
    protected $model = Role::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'key' => 'custom_'.fake()->unique()->lexify('????????'),
            'code' => 'X'.strtoupper(fake()->unique()->lexify('?????')),
            'account_kind' => 'staff',
            'name_en' => fake()->jobTitle(),
            'name_bn' => 'কাস্টম ভূমিকা',
            'is_system' => false,
            'has_login' => true,
        ];
    }
}
