<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Models\User;
use App\Modules\Accounts\Models\DataRightsRequest;
use LogicException;

/**
 * The accept of a deletion (plan-WP-08 decision 33, CR-28): the request becomes `switched_off`, a login `closed`.
 * The signature stands since F0 and it refuses until part F1 fills it.
 */
final class AcceptDeletion
{
    /**
     * @param  string  $typed  the last 3 digits of the requester's masked phone; for origin `operations` the last 4 characters of the request id
     */
    public function handle(User $admin, string $requestId, string $typed): DataRightsRequest
    {
        throw new LogicException('AcceptDeletion is not built yet (plan-WP-08 group F, part F1)');
    }
}
