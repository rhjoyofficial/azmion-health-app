<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Actions\Moves;

use App\Models\User;
use LogicException;

/**
 * The young person takes over their own record (plan-WP-08 decision 38), with their own consent ticks.
 * The signature stands since F0 and it refuses until part F3 fills it.
 */
final class AcceptOwnAccountMove
{
    /**
     * @param  array<string, bool>  $ticks
     * @param  array<string, int>  $versions
     */
    public function handle(User $youngPerson, string $invitationId, array $ticks, array $versions, string $shownLocale): void
    {
        throw new LogicException('AcceptOwnAccountMove is not built yet (plan-WP-08 group F, part F3)');
    }
}
