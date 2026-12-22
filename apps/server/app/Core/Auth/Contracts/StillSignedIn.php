<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use Illuminate\Auth\AuthenticationException;

/**
 * Asked inside a transaction, by an Action that gives something away in the name of an account and that a lock or a sign-out
 * of this account must be able to stop (plan-WP-08 decision 37). The default knows nobody; Foundation binds the real one.
 */
interface StillSignedIn
{
    /**
     * Writes the account's row (without a change), so that this Action and whatever ends the account's sessions run one
     * after the other. Then the account must be active and the device session of this request not signed out.
     *
     * @throws AuthenticationException
     */
    public function assert(string $userId): void;
}
