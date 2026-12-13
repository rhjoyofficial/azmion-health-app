<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Support\Models\Review;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use App\Modules\Calls\Models\Consult;

/**
 * Default: a pending 5-star patient review of a consult.
 *
 * @extends Factory<Review>
 */
final class ReviewFactory extends Factory
{
    protected $model = Review::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            // FK added in 001100: lead replaces with a real parent
            'consult_id' => Consult::factory(),
            'author_user_id' => User::factory(),
            'author_side' => 'patient',
            'rating' => 5,
            'comment' => 'Clear advice and on time.',
            'status' => 'pending',
            'moderated_by' => null,
            'moderated_at' => null,
            'reject_reason' => null,
        ];
    }

    /** The doctor's side: words only, no rating. */
    public function byDoctor(): static
    {
        return $this->state(fn (array $attributes) => [
            'author_user_id' => User::factory()->kind('doctor'),
            'author_side' => 'doctor',
            'rating' => null,
        ]);
    }
}
