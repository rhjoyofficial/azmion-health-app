<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** Which cells of a table are not shown. What belongs to a hidden cell (its money, its time, its stars) is not shown either. */
final readonly class HiddenCells
{
    /**
     * @param  list<string>  $groups
     * @param  bool  $total  the sum of the table is hidden too, because it would tell the one small cell
     */
    public function __construct(public array $groups, public bool $total) {}

    public function hides(string $group): bool
    {
        return in_array($group, $this->groups, true);
    }
}
