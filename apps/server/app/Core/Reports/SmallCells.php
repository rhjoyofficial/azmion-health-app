<?php

declare(strict_types=1);

namespace App\Core\Reports;

/**
 * Finds the cells that would tell who somebody is, and those that must go with them (plan-WP-24 decision 9). A table shows its cells and
 * their sum, so one hidden cell alone is the sum minus the rest: the next smallest goes too, until what is hidden together is not small and
 * can be split in more than one way. Nobody is told which of the hidden cells is the small one. A cell with nothing in it says 0.
 */
final class SmallCells
{
    /** @param  array<array-key, int>  $counts  group => how many */
    public static function in(array $counts, int $min): HiddenCells
    {
        $counts = array_filter($counts);
        asort($counts);
        $hidden = array_keys(array_filter($counts, static fn (int $count): bool => $count < $min));
        if ($hidden === []) {
            return new HiddenCells([], false);
        }
        $rest = array_keys(array_diff_key($counts, array_flip($hidden)));
        while ($rest !== [] && self::tells($counts, $hidden, $min)) {
            $hidden[] = array_shift($rest);
        }

        return new HiddenCells(self::sorted($hidden), self::tells($counts, $hidden, $min));
    }

    /**
     * A table over whole months. What is hidden in one of them is hidden in their sum: the other months can be asked for alone.
     *
     * @param  array<string, array<string, int>>  $months  month => group => how many
     * @param  array<string, string>  $under  group => the larger group whose sum another table shows (a doctor => the field). A group under a
     *                                        hidden one is hidden, and the second cell is looked for under the same one
     */
    public static function overMonths(array $months, int $min, array $under = []): HiddenCells
    {
        $groups = [];
        $total = false;
        foreach ($months as $counts) {
            $families = [];
            foreach ($counts as $group => $count) {
                $families[$under[$group] ?? ''][$group] = $count;
            }
            $above = $under === [] ? new HiddenCells([], false) : self::in(array_map(array_sum(...), $families), $min);
            $total = $total || $above->total;
            foreach ($families as $name => $family) {
                $within = self::in($family, $min);
                $total = $total || ($under === [] && $within->total);
                $groups = [...$groups, ...($above->hides((string) $name) ? array_keys(array_filter($family)) : $within->groups)];
            }
        }

        return new HiddenCells(self::sorted($groups), $total);
    }

    /**
     * Would the sum minus the cells that are shown tell one of these? Each holds at least 1, so a sum no larger than their number tells all.
     *
     * @param  array<array-key, int>  $counts
     * @param  list<array-key>  $hidden
     */
    private static function tells(array $counts, array $hidden, int $min): bool
    {
        $sum = array_sum(array_intersect_key($counts, array_flip($hidden)));

        return count($hidden) < 2 || $sum < $min || $sum <= count($hidden);
    }

    /**
     * @param  list<array-key>  $groups
     * @return list<string>
     */
    private static function sorted(array $groups): array
    {
        $groups = array_values(array_unique(array_map(strval(...), $groups)));
        sort($groups, SORT_STRING);

        return $groups;
    }
}
