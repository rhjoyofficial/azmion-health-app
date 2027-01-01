<?php

declare(strict_types=1);

namespace App\Core\Auth;

use Closure;

/**
 * The login somebody of our staff stands in for in this request: a health worker does something for the patient beside them, and it belongs
 * to the login of the patient (plan-WP-24 decision 24). Bound `scoped`, so it ends with the request. Only who has proved the open session
 * begins it; StillSignedIn then asks for the helper's own sign-in and lets $hold hold the session to the end of the transaction.
 */
final class HelpedLogin
{
    private ?string $loginId = null;

    private ?string $helperId = null;

    private ?Closure $hold = null;

    /** @param  Closure(): void  $hold  throws when the session is over */
    public function begin(string $loginId, string $helperId, Closure $hold): void
    {
        [$this->loginId, $this->helperId, $this->hold] = [$loginId, $helperId, $hold];
    }

    /** The helper who stands in for this login, or null: nobody does. */
    public function helperOf(string $loginId): ?string
    {
        return $this->loginId === $loginId ? $this->helperId : null;
    }

    public function hold(): void
    {
        if ($this->hold !== null) {
            ($this->hold)();
        }
    }
}
