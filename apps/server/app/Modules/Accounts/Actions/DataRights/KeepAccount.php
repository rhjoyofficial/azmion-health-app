<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\DataRights;

use App\Models\User;
use App\Modules\Foundation\SignIn\Surface;
use LogicException;

/**
 * "Keep my account" at the sign-in gate (plan-WP-08 decision 51), on a ticket past the phone code and the PIN.
 * The signature stands since F0 and it refuses until part F1 fills it.
 */
final class KeepAccount
{
    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     */
    public function handle(Surface $surface, string $ticket, array $ticks, array $versions, string $shownLocale): User
    {
        throw new LogicException('KeepAccount is not built yet (plan-WP-08 group F, part F1)');
    }
}
