<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\RatingOf;
use Illuminate\Support\Facades\DB;

/**
 * What everybody reads about a doctor, on their page and in the API (plan-WP-15 decision 38), and the doctor reads no more than that. Words
 * appear with the monthly step that counts them, without a date, a name or their stars; they are gone the moment somebody takes them back,
 * takes them down or switches the account off.
 */
final class PublicReviews
{
    /** So many words of one doctor are shown, the newest first. */
    public const int SHOWN = 20;

    public function __construct(private readonly RatingOf $ratings) {}

    /** @return array{average: string, reviews: int, words: list<string>}|null null: nothing is shown of this doctor */
    public function of(string $doctorId): ?array
    {
        $rating = $this->ratings->one($doctorId);

        return $rating === null ? null : [...$rating, 'words' => $this->words($doctorId)];
    }

    /** @return list<string> */
    private function words(string $doctorId): array
    {
        return array_values(Review::query()->where('doctor_id', $doctorId)->where('status', 'approved')->where('author_side', 'patient')
            ->whereNotNull('counted_at')->whereNotNull('comment')
            ->whereIn('author_user_id', DB::table('users')->select('id')->where('status', 'active'))
            ->orderByDesc('moderated_at')->orderByDesc('id')->limit(self::SHOWN)->pluck('comment')->all());
    }
}
