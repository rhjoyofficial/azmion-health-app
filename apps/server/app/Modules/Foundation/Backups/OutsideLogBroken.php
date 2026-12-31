<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

use RuntimeException;

/** The deletion log outside the database cannot be trusted. The words name a number of ours, never what stands in a file. */
final class OutsideLogBroken extends RuntimeException
{
    public static function because(int $number, string $why): self
    {
        return new self("the deletion log outside, number {$number}: {$why}");
    }
}
