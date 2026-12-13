<?php

declare(strict_types=1);

namespace Database\Factories\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\FamilyGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FamilyGroup>
 */
final class FamilyGroupFactory extends Factory
{
    protected $model = FamilyGroup::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => fake()->lastName().' family',
            'holder_user_id' => User::factory(),
            'max_members_snapshot' => 6,
        ];
    }
}
