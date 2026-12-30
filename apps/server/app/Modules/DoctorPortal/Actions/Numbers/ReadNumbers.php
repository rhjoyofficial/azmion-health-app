<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Actions\Numbers;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\DoctorPortal\Support\DayNumbers;
use Illuminate\Support\Facades\DB;

/**
 * The numbers of one doctor (FR-DPT-06, plan-WP-19 decision 25): today, and the last 7 and 30 days with today. Stars only for the 30 days,
 * only while patients may give them, and only from as many as `reports.min_cell_size`: with fewer the doctor knows who gave which. No money
 * stands here: a share that was taken back would say who complained (plan-WP-13 decision 37).
 */
final readonly class ReadNumbers
{
    private const array SPANS = ['week' => 7, 'month' => 30];

    public function __construct(private DayNumbers $numbers, private SettingsService $settings, private Clock $clock) {}

    /** @return array<string, mixed> WorkNumbers */
    public function handle(string $doctorId): array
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

        return ['spans' => $spans, 'stars' => $this->stars($rows), 'countedAt' => $now->toIso8601ZuluString()];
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
     * @param  list<object>  $rows
     * @return array{average: float|null, fewest: int}|null null while patients give no stars; `average` null while there are too few
     */
    private function stars(array $rows): ?array
    {
        if (! $this->settings->bool('reviews.ratings_enabled')) {
            return null;
        }
        $fewest = $this->settings->int('reports.min_cell_size');
        $count = self::sum($rows, 'rating_count');

        return ['average' => $count < $fewest ? null : round(self::sum($rows, 'rating_sum') / $count, 1), 'fewest' => $fewest];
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
