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
}
