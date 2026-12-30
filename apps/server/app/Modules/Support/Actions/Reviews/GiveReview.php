<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewSide;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Stars and, if they like, words about a consult (plan-WP-15 decision 35), once. It waits: nobody but our people and the author reads the
 * words, which are sealed until somebody has published them.
 */
final class GiveReview
{
    public function __construct(private readonly ReviewSide $side, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @throws SupportProblem */
    public function handle(User $author, string $consultId, int $stars, ?string $words): Review
    {
        $consult = $this->side->consult($author, $consultId);
        if (Review::query()->where('consult_id', $consult->id)->where('author_side', 'patient')->exists()) {
            throw new SupportProblem('review_there');
        }
        $hindrance = $this->side->hindrance($author, $consult);
        if ($hindrance !== null) {
            throw new SupportProblem($hindrance);
        }

        try {
            return DB::transaction(function () use ($author, $consult, $stars, $words): Review {
                $now = $this->clock->now();
                $review = Review::query()->create([
                    'consult_id' => $consult->id, 'author_user_id' => $author->id, 'author_side' => 'patient', 'rating' => $stars, 'comment_enc' => $words,
                    'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
                ])->refresh();
                $this->audit->audit('support.review_given', $review, [], ['status' => 'pending']);

                return $review;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another manager of the same person was faster.
            throw new SupportProblem('review_there');
        }
    }
}
