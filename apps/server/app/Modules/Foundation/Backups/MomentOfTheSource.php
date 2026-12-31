<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Backups;

/** What stands in the database at one exact place of its log, so that a restore up to that place can be counted against it. */
interface MomentOfTheSource
{
    /**
     * @return array{lsn: string, tables: array<string, int>}
     *
     * @throws NoQuietMoment somebody wrote all the time
     */
    public function take(): array;
}
