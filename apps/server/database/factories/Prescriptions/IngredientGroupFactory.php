<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Modules\Prescriptions\Models\Ingredient;
use App\Modules\Prescriptions\Models\IngredientGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a sample member of a made-up group.
 *
 * @extends Factory<IngredientGroup>
 */
final class IngredientGroupFactory extends Factory
{
    protected $model = IngredientGroup::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['group_name' => 'sample group', 'ingredient_id' => Ingredient::factory(), 'source' => 'Test source', 'is_sample' => true];
    }
}
