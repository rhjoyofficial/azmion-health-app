<?php

declare(strict_types=1);

namespace App\Core\Auth;

use App\Core\Auth\Contracts\InviteDoor;
use App\Models\User;

/** Nobody gives anything for an invite. */
final class NoInvites implements InviteDoor
{
    public function isOpen(): bool
    {
        return false;
    }

    public function take(User $user, ?string $code, ?string $deviceHash): void {}
}
