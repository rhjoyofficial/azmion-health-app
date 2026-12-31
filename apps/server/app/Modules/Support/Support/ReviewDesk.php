<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Support\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Which reviews one of our people sees and decides (plan-WP-15 decision 36): all but those where they are the author or the doctor, also
 * with another login on the same number. The right is asked by the route, the rest again by the database (015030).
 */
final class ReviewDesk
{
    /** @return Builder<Review> */
    public static function of(User $staff): Builder
    {
        return Review::query()->whereRaw('NOT review_party(?::uuid, reviews.author_user_id, reviews.doctor_id)', [$staff->id]);
    }

    /** Locked, inside the transaction that decides. @throws SupportProblem when its author has taken it back */
    public static function lock(User $staff, string $id): Review
    {
        $review = self::of($staff)->whereKey($id)->lockForUpdate()->first() ?? throw new NotFoundHttpException;

        return $review->status === 'withdrawn' ? throw new SupportProblem('review_taken_back') : $review;
    }
}
