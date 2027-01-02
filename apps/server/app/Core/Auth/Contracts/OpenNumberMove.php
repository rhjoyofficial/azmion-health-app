<?php

declare(strict_types=1);

namespace App\Core\Auth\Contracts;

use App\Models\User;

/**
 * The open request to move the own account to another number (plan-WP-08 decision 37), for the security page of the patient website.
 * Accounts binds it; unbound, the page shows none (R9: Foundation uses no Accounts class).
 */
interface OpenNumberMove
{
    /**
     * Null while nothing waits that the owner could stop. Only the last three digits of the new number: whoever asked may be the owner,
     * who knows it, and the number of a stranger is not ours to show.
     *
     * @return array{newPhoneLast3: string, askedAt: string, objectUrl: string}|null NumberMoveProps of types/auth-pages.d.ts
     */
    public function of(User $owner): ?array;
}
