<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The invite code that somebody types while they make their account (plan-WP-14 decision 7). Accounts asks, Perks answers, and neither knows the
 * other. Without Perks nobody takes invites.
 */
interface InviteDoor
{
    /** Is a new code taken now? The field is shown only then. */
    public function isOpen(): bool;

    /**
     * Inside the transaction of the sign-up. It never stops the sign-up: a wrong code is only counted, and an error of ours is reported.
     *
     * @param  string|null  $deviceHash  the hashed install id of the app, 32 raw bytes; the website sends none
     */
    public function take(User $user, ?string $code, ?string $deviceHash): void;
}
