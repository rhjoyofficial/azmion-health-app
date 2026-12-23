<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Modules\Accounts\Models\DataRightsRequest;
use LogicException;

/**
 * Erases a person without a login (plan-WP-08 decision 33), inside the transaction and under the locks of RunDeletion.
 * The signature stands since F0 and it refuses until part F2 fills it.
 */
final class EraseDependant
{
    public function handle(DataRightsRequest $request): void
    {
        throw new LogicException('EraseDependant is not built yet (plan-WP-08 group F, part F2)');
    }
}
