<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewSide;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Whoever wrote a review takes it back, at any time and for good (plan-WP-15 decision 39), and nobody else does, also not another manager
 * of the same person: for them there is nothing to take back. The words are gone at once, also here, and the stars leave the number of the
 * doctor with its next step. It wins over a publishing that comes at the same moment (race N7).
 */
final class TakeBackReview
{
    public function __construct(private readonly ReviewSide $side, private readonly AuditLogger $audit) {}

    public function handle(User $user, string $consultId): void
    {
        $consult = $this->side->consult($user, $consultId);
        DB::transaction(function () use ($user, $consult): void {
            $review = Review::query()->where('consult_id', $consult->id)->where('author_side', 'patient')->lockForUpdate()->first() ?? throw new NotFoundHttpException;
            if ($review->author_user_id !== $user->id) {
                throw new NotFoundHttpException;
            }
            if ($review->status === 'withdrawn') {
                return;
            }
            $before = $review->status;
            $review->update(['status' => 'withdrawn', 'comment' => null, 'comment_enc' => null, 'words_left_out' => null]);
            $this->audit->audit('support.review_taken_back', $review, ['status' => $before], ['status' => 'withdrawn']);
        }, 3);
    }
}
