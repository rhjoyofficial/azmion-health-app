<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use LogicException;

/**
 * Takes back an accept made by mistake (plan-WP-08 decision 33).
 * The signature stands since F0 and it refuses until part F1 fills it.
 */
final class UndoDeletionAccept
{
    public function handle(User $admin, string $requestId, string $reason): DataRightsRequest
    {
        throw new LogicException('UndoDeletionAccept is not built yet (plan-WP-08 group F, part F1)');
    }
}
