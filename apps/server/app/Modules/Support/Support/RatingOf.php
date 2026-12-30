<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Core\Settings\SettingsService;
use Illuminate\Support\Facades\DB;

/**
 * The public number of a doctor (plan-WP-15 decision 38): the average with one decimal and how many it is made of, as CountReviewsJob
 * wrote it on the first of the month. Nothing at all while ratings are not shown, and nothing below `reviews.min_to_show`: a doctor with
 * two reviews could tell who gave them.
 */
final class RatingOf
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * @param  list<string>  $doctorIds
     * @return array<string, array{average: string, reviews: int}> a doctor without a public number is not in it
     */
    public function many(array $doctorIds): array
    {
        if ($doctorIds === [] || ! $this->settings->bool('reviews.ratings_enabled')) {
            return [];
        }
        $rows = DB::table('doctor_ratings')->whereIn('doctor_id', $doctorIds)->where('reviews', '>=', $this->settings->int('reviews.min_to_show'))->get(['doctor_id', 'reviews', 'stars']);

        return array_column($rows->map(fn (object $row): array => [
            'id' => $row->doctor_id, 'rating' => ['average' => self::average($row->stars, $row->reviews), 'reviews' => $row->reviews],
        ])->all(), 'rating', 'id');
    }

    /** @return array{average: string, reviews: int}|null */
    public function one(string $doctorId): ?array
    {
        return $this->many([$doctorId])[$doctorId] ?? null;
    }

    /** Whole numbers only: 4.25 is 4.3 on every machine. */
    public static function average(int $stars, int $reviews): string
    {
        $tenths = intdiv($stars * 20 + $reviews, $reviews * 2);

        return intdiv($tenths, 10).'.'.($tenths % 10);
    }
}
