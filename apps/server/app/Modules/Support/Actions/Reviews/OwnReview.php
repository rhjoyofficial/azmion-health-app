<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Models\User;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewSide;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The page of one consult for whoever may review it (plan-WP-15 decisions 35 and 39): the stars to give, or what became of the review that is
 * there. Only whoever wrote the words reads them again; another manager of the same person sees that there is one.
 */
final class OwnReview
{
    /** With so few stars the page offers a complaint, because a review gets no answer. */
    private const int UNHAPPY = 2;

    public function __construct(private readonly ReviewSide $side) {}

    /** @return array<string, mixed> */
    public function show(User $reader, string $consultId): array
    {
        $consult = $this->side->consult($reader, $consultId);
        $review = Review::query()->where('consult_id', $consult->id)->where('author_side', 'patient')->first();
        $why = $review === null ? $this->side->hindrance($reader, $consult) : null;

        return [
            'consultId' => $consult->id,
            'doctor' => DB::table('doctors')->where('id', $consult->doctor_id)->whereNull('erased_at')->value('full_name'),
            'heldAt' => $consult->started_at === null ? null : CarbonImmutable::parse($consult->started_at)->toIso8601ZuluString(),
            'canGive' => $review === null && $why === null,
            'why' => $why,
            'until' => $review === null && $why === null ? ReviewSide::until($consult->closed_at)->toIso8601ZuluString() : null,
            'review' => $review === null ? null : [
                'state' => self::state($review),
                'stars' => $review->rating,
                'isOwn' => $review->author_user_id === $reader->id,
                'words' => $review->author_user_id === $reader->id ? $review->comment_enc : null,
                'reason' => $review->status === 'withdrawn' ? null : ($review->words_left_out ?? $review->reject_reason),
                'givenAt' => $review->created_at->toIso8601ZuluString(),
                'offersComplaint' => $review->status !== 'withdrawn' && $review->rating <= self::UNHAPPY,
            ],
        ];
    }

    /** @return 'waiting'|'published'|'stars_only'|'not_shown'|'taken_back' */
    public static function state(Review $review): string
    {
        return match ($review->status) {
            'pending' => 'waiting', 'approved' => $review->words_left_out === null ? 'published' : 'stars_only', 'withdrawn' => 'taken_back', default => 'not_shown'
        };
    }
}
