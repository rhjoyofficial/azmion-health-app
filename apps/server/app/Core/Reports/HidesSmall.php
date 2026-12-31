<?php

declare(strict_types=1);

namespace App\Core\Reports;

use App\Core\Settings\SettingsService;

/**
 * What of the sums is not shown to somebody who may recognise nobody (plan-WP-24 decision 9). Every column that counts people is a table of
 * its own over the groups of a month, and what hangs on a count (its money, its time) goes with it.
 *
 * Money of a group in which nothing was counted belongs to somebody we do not count, so it weighs as one. Both looks are taken, with that
 * weight and without, and what either hides is hidden: more than one look alone needs, never less.
 */
final readonly class HidesSmall
{
    public function __construct(private SettingsService $settings) {}

    public function min(): int
    {
        return $this->settings->int('reports.min_cell_size');
    }

    /**
     * For a report that has a row for each month.
     *
     * @param  array<string, array<string, int>>  $counts  month => group => how many
     * @param  array<string, array<string, bool>>  $hasMoney  month => group => does money hang on it
     * @return array<string, HiddenCells> by month
     */
    public function inEachMonth(array $counts, array $hasMoney = []): array
    {
        $hidden = [];
        foreach (self::weights($counts, $hasMoney) as $month => $weights) {
            $hidden[$month] = self::either(SmallCells::in($counts[$month] ?? [], $this->min()), SmallCells::in($weights, $this->min()));
        }

        return $hidden;
    }

    /**
     * For a report that adds the months up.
     *
     * @param  array<string, array<string, int>>  $counts  month => group => how many
     * @param  array<string, array<string, bool>>  $hasMoney  month => group => does money hang on it
     * @param  array<string, string>  $under  group => the larger group whose sum another report shows
     */
    public function overMonths(array $counts, array $hasMoney = [], array $under = []): HiddenCells
    {
        return self::either(SmallCells::overMonths($counts, $this->min(), $under), SmallCells::overMonths(self::weights($counts, $hasMoney), $this->min(), $under));
    }

    /**
     * @param  array<string, array<string, int>>  $counts
     * @param  array<string, array<string, bool>>  $hasMoney
     * @return array<string, array<string, int>>
     */
    private static function weights(array $counts, array $hasMoney): array
    {
        foreach ($hasMoney as $month => $groups) {
            $counts[$month] ??= [];
            foreach (array_keys(array_filter($groups)) as $group) {
                $counts[$month][$group] = max(1, $counts[$month][$group] ?? 0);
            }
        }

        return $counts;
    }

    private static function either(HiddenCells $one, HiddenCells $other): HiddenCells
    {
        $groups = array_values(array_unique([...$one->groups, ...$other->groups]));
        sort($groups, SORT_STRING);

        return new HiddenCells($groups, $one->total || $other->total);
    }
}
