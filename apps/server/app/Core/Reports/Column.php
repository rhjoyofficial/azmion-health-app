<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** One column of a report. Its head is the word `reports.column.<key>`. */
final readonly class Column
{
    /** @param  Unit|null  $unit  null: text, written as it is
     * @param  bool  $adds  it has a sum in the last row */
    public function __construct(public string $key, public ?Unit $unit = null, public bool $adds = false) {}
}
