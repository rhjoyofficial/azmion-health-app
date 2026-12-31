<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** How much of a report somebody sees (plan-WP-24 decisions 7 and 9). */
enum Sight: string
{
    /** Every row, by the number of its booking or payment. */
    case Rows = 'rows';

    /** Sums of whole months, without the small ones. */
    case Sums = 'sums';

    /**
     * Whoever works with the rows sees them, also when another role of theirs sees sums only.
     *
     * @param  list<string>  $roles  of the person
     * @param  list<string>  $rows
     * @param  list<string>  $sums
     */
    public static function of(array $roles, array $rows, array $sums): ?self
    {
        return match (true) {
            array_intersect($rows, $roles) !== [] => self::Rows,
            array_intersect($sums, $roles) !== [] => self::Sums,
            default => null,
        };
    }
}
