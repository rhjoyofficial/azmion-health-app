<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Numbers;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\DoctorPortal\Support\DayNumbers;
use App\Modules\Support\Support\RatingOf;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of one doctor (FR-DPT-06, plan-WP-19 decision 25): today, and the last 7 and 30 days with today. The stars are the number the
 * public sees and no live one, which would give away single stars (plan-WP-15 decision 37). No money stands here: a share that was taken
 * back would say who complained (plan-WP-13 decision 37).
 */
final readonly class ReadNumbers
{
    private const array SPANS = ['week' => 7, 'month' => 30];

    public function __construct(private DayNumbers $numbers, private SettingsService $settings, private RatingOf $ratings, private Clock $clock) {}

    /**
     * @param  bool  $isSums  for somebody who reads sums and nobody: no number that tells of fewer than the smallest group (RL-12)
     * @return array<string, mixed> WorkNumbers
     */
    public function handle(string $doctorId, bool $isSums = false): array
    {
        $now = $this->clock->now();
        $today = $this->numbers->of($doctorId, $now);
        $spans = ['today' => self::span([$today])];
        $rows = [];
        foreach (self::SPANS as $name => $days) {
            $rows = [$today, ...DB::table('doctor_daily_stats')->where('doctor_id', $doctorId)
                ->where('day', '>', DhakaTime::date($now->subDays($days)))->where('day', '<', DhakaTime::date($now))->get()->all()];
            $spans[$name] = self::span($rows);
        }

        $min = $isSums ? $this->settings->int('reports.min_cell_size') : null;

        return ['spans' => $min === null ? $spans : self::withoutSmall($spans, $min), 'stars' => $this->stars($doctorId), 'countedAt' => $now->toIso8601ZuluString(), 'hiddenUnder' => $min];
    }

    /**
     * @param  list<object>  $rows
     * @return array{consults: int, waitSeconds: int|null, lengthSeconds: int|null, noShows: int}
     */
    private static function span(array $rows): array
    {
        return [
            'consults' => self::sum($rows, 'consults'),
            'waitSeconds' => self::average($rows, 'avg_wait_s'),
            'lengthSeconds' => self::average($rows, 'avg_duration_s'),
            'noShows' => self::sum($rows, 'no_shows'),
        ];
    }

    /**
     * Today lies in the 7 days and those in the 30: a number stands there when neither it nor what it has more than the last one that is
     * shown is small. The averages go with their consults.
     *
     * @param  array<string, array{consults: int, waitSeconds: int|null, lengthSeconds: int|null, noShows: int}>  $spans  from the shortest
     * @return array<string, array{consults: int|null, waitSeconds: int|null, lengthSeconds: int|null, noShows: int|null}>
     */
    private static function withoutSmall(array $spans, int $min): array
    {
        $shown = ['consults' => 0, 'noShows' => 0];
        foreach ($spans as $name => $span) {
            foreach (array_keys($shown) as $what) {
                $more = $span[$what] - $shown[$what];
                if ($more > 0 && $more < $min) {
                    $spans[$name][$what] = null;
                } else {
                    $shown[$what] = $span[$what];
                }
            }
            if ($spans[$name]['consults'] === null) {
                $spans[$name] = [...$spans[$name], 'waitSeconds' => null, 'lengthSeconds' => null];
            }
        }

        return $spans;
    }

    /** @return array{average: float|null, fewest: int}|null null while patients give no stars; `average` null while the public sees none */
    private function stars(string $doctorId): ?array
    {
        if (! $this->settings->bool('reviews.ratings_enabled')) {
            return null;
        }
        $average = $this->ratings->one($doctorId)['average'] ?? null;

        return ['average' => $average === null ? null : (float) $average, 'fewest' => $this->settings->int('reviews.min_to_show')];
    }

    /** @param  list<object>  $rows */
    private static function sum(array $rows, string $column): int
    {
        return array_sum(array_map(static fn (object $row): int => (int) $row->{$column}, $rows));
    }

    /**
     * Over the consults, not over the days.
     *
     * @param  list<object>  $rows
     */
    private static function average(array $rows, string $column): ?int
    {
        $rows = array_filter($rows, static fn (object $row): bool => $row->{$column} !== null);
        $consults = self::sum(array_values($rows), 'consults');

        return $consults === 0 ? null : (int) round(array_sum(array_map(static fn (object $row): int => self::sum([$row], $column) * self::sum([$row], 'consults'), $rows)) / $consults);
    }
}
