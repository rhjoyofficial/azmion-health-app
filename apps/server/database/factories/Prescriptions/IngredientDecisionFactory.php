<?php

declare(strict_types=1);

namespace Database\Factories\Prescriptions;

use App\Models\User;
use App\Modules\Prescriptions\Models\IngredientDecision;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the open question whether a new content may be written.
 *
 * @extends Factory<IngredientDecision>
 */
final class IngredientDecisionFactory extends Factory
{
    protected $model = IngredientDecision::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'new_content', 'name' => fake()->unique()->lexify('content-??????'), 'ingredient_id' => null, 'group_name' => null,
            'reason' => 'Asked in a test', 'source' => 'Test source', 'asked_by' => User::factory()->kind('staff'),
        ];
    }

    /** Answered by a second person, right after it was asked. */
    public function answered(string $answer = 'yes'): static
    {
        return $this->afterCreating(function (IngredientDecision $decision) use ($answer): void {
            $decision->update(['answer' => $answer, 'decided_at' => CarbonImmutable::now(), 'decided_by' => User::factory()->kind('staff')->create()->id]);
        });
    }
}
