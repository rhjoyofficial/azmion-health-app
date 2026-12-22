<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Consent;

use App\Models\User;
use LogicException;

/**
 * The stand-in of DeletionOnWithdrawal until the data-rights Actions are joined to it (plan-WP-08 step 4). It fails
 * closed: a withdrawal of the required tick that could not open its deletion request writes nothing at all, because
 * the transaction of WithdrawConsent ends with this exception. Nothing can be open before the joining, so cancel has
 * nothing to do.
 */
final class DeletionNotJoined implements DeletionOnWithdrawal
{
    public function open(User $actor, string $personId): void
    {
        throw new LogicException('the deletion request of a consent withdrawal is not joined yet (plan-WP-08 step 4)');
    }

    public function cancel(User $actor, string $personId): void {}
}
