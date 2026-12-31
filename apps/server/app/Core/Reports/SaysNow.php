<?php

declare(strict_types=1);

namespace App\Core\Reports;

/** A report whose page also says what stands open at this moment. That belongs to no days, so it is in no file and in no sum. */
interface SaysNow
{
    /** @return array<string, array{unit: Unit, value: int}> word `reports.now.<key>` => value */
    public function now(Sight $sight): array;
}
