<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

/**
 * What ends when an account is locked, opened again, or taken back by its owner (plan-WP-08, reviews RW8AF F1 and RW8AF2
 * finding 1): the invitations the account has sent let nobody in any more, as its open tickets do not. The person can send
 * them again; whoever had the phone cannot. The default has nothing to end; Accounts binds the real one.
 */
interface SentInvitations
{
    /** The reasons, as the audit row of each ended invitation holds them. */
    public const string ACCOUNT_LOCKED = 'account_locked';

    public const string SIGNED_OUT_EVERYWHERE = 'signed_out_everywhere';

    public const string PHONE_MOVED = 'phone_moved';

    public const string PIN_RESET = 'pin_reset';

    /** The account was deleted for good (plan-WP-08 decision 33). */
    public const string PERSON_ERASED = 'person_erased';

    /**
     * Ends every invitation of this account that still waits. Called inside the caller's transaction, under the row lock
     * of the account, which every writer takes before an invitation row it shares with this one.
     *
     * @param  self::*  $reason
     */
    public function endAll(string $userId, string $reason): void;
}
