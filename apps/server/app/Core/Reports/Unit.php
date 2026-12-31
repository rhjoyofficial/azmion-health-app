<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** What a number counts. Money is whole taka, as in the books. */
enum Unit: string
{
    case Count = 'count';
    case Taka = 'taka';
    case Seconds = 'seconds';
}
