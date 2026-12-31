<?php

declare(strict_types=1);

namespace App\Core\Reports;

/**
 * The sums of a report: a row for each month and group (a speciality, a topic), a column for each number, without the cells that are hidden
 * (plan-WP-24 decision 9). A hidden cell is not in the row at all, so neither the page nor the file ever gets its value.
 */
final class MonthTable
{
    /** @var array<string, array<string, array<string, int|null>>> column => month => group => value */
    private array $cells = [];

    /** @var array<string, int|null> column => what stands where there was nothing */
    private array $none = [];

    /** @var array<string, array<string, HiddenCells>> column => month => what is not shown */
    private array $hidden = [];

    /**
     * @param  string  $group  the column that names the group
     * @param  array<string, string>  $names  group => its word, in the order of the rows; '' is what has none
     * @param  string|null  $only  one group of them
     */
    public function __construct(private readonly string $group, private readonly array $names, private readonly ?string $only = null) {}

    /**
     * @param  list<Slice>  $slices  divided by month and by one more part
     * @return array<string, array<string, int>> month => group => value
     */
    public static function of(array $slices, Part $part): array
    {
        $table = [];
        foreach ($slices as $slice) {
            [$month, $group] = [(string) $slice->parts[Part::Month->value], (string) $slice->parts[$part->value]];
            $table[$month][$group] = $slice->value + ($table[$month][$group] ?? 0);
        }

        return $table;
    }

    /**
     * @param  array<string, array<string, int|null>>  $cells  month => group => value
     * @param  array<string, HiddenCells>  $hidden  by month
     * @param  int|null  $none  what stands where there was nothing: 0, or null for an average
     */
    public function column(string $key, array $cells, array $hidden, ?int $none = 0): self
    {
        $this->none[$key] = $none;
        $this->cells[$key] = $cells;
        $this->hidden[$key] = $hidden;

        return $this;
    }

    /** @return list<array<string, int|string|null>> */
    public function rows(): array
    {
        $months = array_keys(array_merge(...array_values($this->cells)));
        sort($months, SORT_STRING);

        $rows = [];
        foreach ($months as $month) {
            foreach ($this->only === null ? $this->names : array_intersect_key($this->names, [$this->only => 1]) as $group => $name) {
                $group = (string) $group;
                $row = [];
                $isThere = false;
                foreach ($this->cells as $key => $cells) {
                    $value = $cells[$month][$group] ?? $this->none[$key];
                    $isThere = $isThere || ($value ?? 0) !== 0;
                    if (! $this->hides($key, (string) $month, $group)) {
                        $row[$key] = $value;
                    }
                }
                if ($isThere) {
                    $rows[] = ['month' => (string) $month, $this->group => $name, ...$row];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, int>
     */
    public function sums(array $keys): array
    {
        $sums = [];
        foreach ($keys as $key) {
            $sum = 0;
            foreach ($this->cells[$key] as $month => $cells) {
                if ($this->only === null ? ($this->hidden[$key][$month] ?? null)?->total === true : $this->hides($key, (string) $month, $this->only)) {
                    continue 2;
                }
                $sum += $this->only === null ? array_sum($cells) : ($cells[$this->only] ?? 0);
            }
            $sums[$key] = $sum;
        }

        return $sums;
    }

    private function hides(string $key, string $month, string $group): bool
    {
        return ($this->hidden[$key][$month] ?? null)?->hides($group) === true;
    }
}
