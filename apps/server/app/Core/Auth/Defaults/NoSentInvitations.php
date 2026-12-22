<?php

declare(strict_types=1);

namespace App\Core\Auth\Defaults;

use App\Core\Auth\Contracts\SentInvitations;

/** Nothing sends invitations until Accounts binds its own answer, so there is nothing to end. */
final class NoSentInvitations implements SentInvitations
{
    public function endAll(string $userId, string $reason): void {}
}
