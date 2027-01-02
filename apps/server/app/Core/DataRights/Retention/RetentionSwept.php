<?php

declare(strict_types=1);

namespace App\Core\DataRights\Retention;

/** One batch: the rows and files that went, and the last row it looked at. Null: there was nothing left to look at. */
final readonly class RetentionSwept
{
    public function __construct(public int $rows, public int $files, public ?string $last) {}
}
