<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use LogicException;

/**
 * "Keep the record of {name}" (plan-WP-08 decision 51): any managing adult, alone, without a step-up.
 * The signature stands since F0 and it refuses until part F1 fills it.
 */
final class KeepDependant
{
    public function handle(User $actor, string $requestId): DataRightsRequest
    {
        throw new LogicException('KeepDependant is not built yet (plan-WP-08 group F, part F1)');
    }
}
