<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use LogicException;

/**
 * A family manager starts the move of a dependant to their own login (plan-WP-08 decision 38).
 * The signature stands since F0 and it refuses until part F3 fills it.
 */
final class StartOwnAccountMove
{
    public function handle(User $actor, string $personId, string $phone): AccountInvitation
    {
        throw new LogicException('StartOwnAccountMove is not built yet (plan-WP-08 group F, part F3)');
    }
}
