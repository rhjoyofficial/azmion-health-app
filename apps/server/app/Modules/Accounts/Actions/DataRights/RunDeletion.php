<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use LogicException;

/**
 * The end of a deletion (plan-WP-08 decision 33). A system Action: only EraseDuePersonJob calls it, no route leads here.
 * The signature stands since F0 and it refuses until part F2 fills it.
 */
final class RunDeletion
{
    public function handle(string $requestId): void
    {
        throw new LogicException('RunDeletion is not built yet (plan-WP-08 group F, part F2)');
    }
}
