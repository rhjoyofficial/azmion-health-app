<?php

declare(strict_types=1);

namespace App\Core\Reports;

use App\Models\User;

/**
 * A report is a class and no table (plan-WP-24): its rows live where they always lived. The page shows its first rows and its sums, the
 * file is written from the same class with the same question. A module gives its own: $this->app->tag([MyReport::class], Report::TAG);
 *
 * No name, no phone, no birth date, no reason of a visit and no word of a complaint stands in a row (Default 1): a report says the number
 * of the booking or the payment, and whoever must know opens it in the panel, where that is logged.
 */
interface Report
{
    public const string TAG = 'core.reports.report';

    /** Its name in the address and in the words `reports.<key>.name`. */
    public function key(): string;

    /** Null: this report is not for them. Asked for the page, for the order of a file, when it is made and when it is taken. */
    public function sight(User $user): ?Sight;

    /** @return array<string, array<string, string>> what it can be narrowed to beside the days: Part value => (which one => its word) */
    public function narrows(Sight $sight): array;

    /** @return list<Column> */
    public function columns(Sight $sight): array;

    /**
     * One after the other, never all in memory, always in the same order.
     *
     * @return iterable<array<string, int|string|null>> column => value; a column that is not there is hidden because it is small
     */
    public function rows(Ask $ask): iterable;

    /**
     * Asked from the database on its own and not added up from the rows: the file is only given out when both agree.
     *
     * @return array<string, int> column => sum; a sum that is not there is hidden
     */
    public function sums(Ask $ask): array;
}
