<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Time\Clock;
use App\Modules\Support\Support\LoginNames;
use Illuminate\Support\Facades\DB;

/**
 * For the admins alone (plan-WP-15 decision 36, T19): what waits and what our people decided, per number of stars and per person of ours. If
 * one star waits longer than five, or one of us refuses nothing but low ones, it stands here.
 */
final class ReviewNumbers
{
    public const int DAYS = 90;

    private const array NONE = ['waiting' => 0, 'published' => 0, 'stars_only' => 0, 'refused' => 0, 'taken_down' => 0];

    private const string STATE = "CASE WHEN status = 'pending' THEN 'waiting' WHEN status = 'approved' THEN CASE WHEN words_left_out IS NULL THEN 'published' ELSE 'stars_only' END
        WHEN taken_down_at IS NULL THEN 'refused' ELSE 'taken_down' END";

    public function __construct(private readonly Clock $clock) {}

    /** @return array{days: int, byStars: list<array<string, int|string|null>>, byStaff: list<array<string, int|string|null>>} */
    public function handle(): array
    {
        $byStars = array_fill_keys([1, 2, 3, 4, 5], [...self::NONE, 'oldest' => null]);
        $byStaff = [];
        $now = $this->clock->now();
        foreach (DB::table('reviews')->where('author_side', 'patient')->where('status', 'pending')->groupBy('rating')->selectRaw('rating, count(*) AS n, min(created_at) AS oldest')->get() as $row) {
            $byStars[$row->rating]['waiting'] = (int) $row->n;
            $byStars[$row->rating]['oldest'] = (int) $now->parse($row->oldest)->diffInDays($now);
        }
        $decided = DB::table('reviews')->where('author_side', 'patient')->whereIn('status', ['approved', 'rejected'])->where('moderated_at', '>=', $now->subDays(self::DAYS))
            ->groupByRaw('1, 2, 3')->selectRaw('rating, moderated_by, '.self::STATE.' AS state, count(*) AS n')->get();
        foreach ($decided as $row) {
            $byStars[$row->rating][$row->state] += (int) $row->n;
            $byStaff[$row->moderated_by ?? ''] ??= self::NONE;
            $byStaff[$row->moderated_by ?? ''][$row->state] += (int) $row->n;
        }
        $names = LoginNames::of(array_keys($byStaff));

        return [
            'days' => self::DAYS,
            'byStars' => array_map(fn (int $stars): array => ['stars' => $stars, ...$byStars[$stars]], [1, 2, 3, 4, 5]),
            'byStaff' => array_map(fn (string $id): array => ['name' => $names[$id] ?? null, ...array_diff_key($byStaff[$id], ['waiting' => 0])], array_keys($byStaff)),
        ];
    }
}
