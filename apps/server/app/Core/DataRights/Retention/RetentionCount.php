<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

/** What a rule would take now, without taking it: `due` may go, `held` is past its time and stays under a legal hold, `total` is its table. */
final readonly class RetentionCount
{
    public function __construct(public int $due, public int $held, public int $total) {}
}
