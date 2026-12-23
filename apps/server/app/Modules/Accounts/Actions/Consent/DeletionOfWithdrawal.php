<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use LogicException;

/**
 * The deletion request of a withdrawn required consent (plan-WP-08 decisions 24 and 29). Part F3 fills it; it is not bound
 * before that: DeletionNotJoined stays, so a withdrawal of the required tick keeps failing closed.
 */
final class DeletionOfWithdrawal implements DeletionOnWithdrawal
{
    public function open(User $actor, string $personId): void
    {
        throw new LogicException('DeletionOfWithdrawal is not built yet (plan-WP-08 group F, part F3)');
    }

    public function cancel(User $actor, string $personId): void
    {
        throw new LogicException('DeletionOfWithdrawal is not built yet (plan-WP-08 group F, part F3)');
    }
}
