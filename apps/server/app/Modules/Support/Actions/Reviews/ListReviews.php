<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Jobs\LateReviewsJob;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\LoginNames;
use App\Modules\Support\Support\ReviewDesk;
use App\Modules\Support\Support\ReviewMarks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The reviews for our own people (plan-WP-15 decision 36): what waits, the oldest first, and what was decided, the newest first. No name of
 * a patient stands here: nobody needs it to read the words. What was taken back is in no list.
 */
final class ListReviews
{
    public const array STATES = ['waiting', 'published', 'stars_only', 'refused', 'taken_down'];

    public function __construct(private readonly ReviewMarks $marks, private readonly Clock $clock) {}

    /** @return Paginated<array{id: string, stars: int|null, words: string|null, marks: list<string>, doctor: string|null, reason: string|null, givenAt: string, isLate: bool, decidedAt: string|null, decidedBy: string|null}> */
    public function handle(User $staff, Request $request): Paginated
    {
        $state = $request->input('filter.state', 'waiting');
        $side = $request->input('filter.side', 'patient');
        $reviews = ReviewDesk::of($staff)->where('author_side', in_array($side, ['patient', 'doctor'], true) ? $side : throw InvalidListQuery::filter('side', 'patient or doctor.'));
        match ($state) {
            'waiting' => $reviews->where('status', 'pending'),
            'published' => $reviews->where('status', 'approved')->whereNull('words_left_out'),
            'stars_only' => $reviews->where('status', 'approved')->whereNotNull('words_left_out'),
            'refused' => $reviews->where('status', 'rejected')->whereNull('taken_down_at'),
            'taken_down' => $reviews->where('status', 'rejected')->whereNotNull('taken_down_at'),
            default => throw InvalidListQuery::filter('state', 'Not a state of a review.'),
        };
        $page = ListQuery::from($request)->filters([
            'state' => fn (Builder $query, string $asked): Builder => $query,
            'side' => fn (Builder $query, string $asked): Builder => $query,
            'stars' => fn (Builder $query, string $stars): Builder => preg_match('/\A[1-5]\z/', $stars) === 1 ? $query->where('rating', (int) $stars) : throw InvalidListQuery::filter('stars', 'From 1 to 5.'),
        ])->defaultSort($state === 'waiting' ? 'created_at' : '-moderated_at')->cursor($reviews);

        $staffNames = LoginNames::of(array_column($page->data, 'moderated_by'));
        $doctors = LoginNames::ofDoctors(array_column($page->data, 'doctor_id'));
        $lateFrom = $this->clock->now()->subDays(LateReviewsJob::DAYS);

        return $page->through(fn (Review $one): array => [
            'id' => $one->id,
            'stars' => $one->rating,
            'words' => $one->comment_enc,
            'marks' => $one->status === 'pending' ? $this->marks->of($one->comment_enc) : [],
            'doctor' => $doctors[$one->doctor_id] ?? null,
            'reason' => $one->words_left_out ?? $one->reject_reason,
            'givenAt' => $one->created_at->toIso8601ZuluString(),
            'isLate' => $one->status === 'pending' && $one->created_at->lte($lateFrom),
            'decidedAt' => $one->moderated_at?->toIso8601ZuluString(),
            'decidedBy' => $staffNames[$one->moderated_by] ?? null,
        ]);
    }
}
