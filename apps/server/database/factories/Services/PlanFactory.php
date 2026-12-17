<?php

declare(strict_types=1);

namespace Database\Factories\Services;

use App\Modules\Services\Models\Plan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: an active 3,000 taka sample family plan for a year, up to 4 members, 12 GP consults.
 *
 * @extends Factory<Plan>
 */
final class PlanFactory extends Factory
{
    protected $model = Plan::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'family',
            'code' => 'sample_plan_'.fake()->unique()->numerify('######'),
            'name_en' => 'Sample family plan',
            'name_bn' => 'নমুনা পারিবারিক প্ল্যান',
            'price_taka' => 3000,
            'period_days' => 365,
            'max_members' => 4,
            'benefits' => ['gp_consult_count' => 12],
            'is_active' => true,
        ];
    }
}
