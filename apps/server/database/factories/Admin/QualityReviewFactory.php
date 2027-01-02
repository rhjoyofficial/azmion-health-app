<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: a consult assigned to a staff reviewer in this week's sample, not judged yet.
 *
 * @extends Factory<QualityReview>
 */
final class QualityReviewFactory extends Factory
{
    protected $model = QualityReview::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory(),
            'sample_batch' => '2026-W51',
            'reviewer_id' => User::factory()->kind('staff'),
            'criteria' => ['history taken', 'advice clear'],
            'status' => 'assigned',
        ];
    }

    public function done(): static
    {
        return $this->state(fn (array $attributes) => ['status' => 'done', 'done_at' => CarbonImmutable::now(), 'scores' => ['history taken' => 'yes', 'advice clear' => 'partly'], 'total_score' => 75]);
    }
}
