<?php

declare(strict_types=1);

namespace Database\Factories\Support;

use App\Models\User;
use App\Modules\Calls\Models\Consult;
use App\Modules\Support\Models\Review;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Default: a 5-star review of a consult that was held to its end; it waits, as every new one (015030). What our people decide comes
 * after it, as on the page.
 *
 * @extends Factory<Review>
 */
final class ReviewFactory extends Factory
{
    public const string WORDS = 'Clear advice and on time.';

    protected $model = Review::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'consult_id' => Consult::factory()->closed(),
            'author_user_id' => User::factory(),
            'author_side' => 'patient',
            'rating' => 5,
            'comment_enc' => self::WORDS,
            'status' => 'pending',
        ];
    }

    /** The doctor's side: words only, no rating, by the doctor of the consult. */
    public function byDoctor(): static
    {
        return $this->state(fn (array $attributes) => [
            'author_user_id' => fn (array $attributes) => DB::table('doctors')->where('id', Consult::query()->whereKey($attributes['consult_id'])->value('doctor_id'))->value('user_id'),
            'author_side' => 'doctor',
            'rating' => null,
        ]);
    }

    /** Published by $moderator with its words. */
    public function approvedBy(User $moderator): static
    {
        return $this->afterCreating(function (Review $review) use ($moderator): void {
            $review->forceFill([
                'status' => 'approved', 'moderated_by' => $moderator->id, 'moderated_at' => CarbonImmutable::now(),
                'comment' => $review->author_side === 'patient' ? $review->comment_enc : null,
            ])->save();
        });
    }

    /** Refused by $moderator. */
    public function rejectedBy(User $moderator, string $reason = 'advertising'): static
    {
        return $this->afterCreating(fn (Review $review) => $review->forceFill([
            'status' => 'rejected', 'moderated_by' => $moderator->id, 'moderated_at' => CarbonImmutable::now(), 'reject_reason' => $reason,
        ])->save());
    }
}
