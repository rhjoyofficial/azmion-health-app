<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

/**
 * What Foundation asks the Accounts module when an account is locked or opened again (plan-WP-08, review RW8AF F1): the
 * invitations the account has sent let nobody in any more, as its open tickets do not. The default has nothing to end;
 * Accounts binds the real one.
 */
interface SentInvitations
{
    /**
     * Ends every invitation of this account that still waits. Called inside the caller's transaction, under the row lock
     * of the account, which every writer takes before an invitation row it shares with this one.
     */
    public function endAll(string $userId): void;
}
