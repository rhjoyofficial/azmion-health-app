<?php

declare(strict_types=1);

namespace App\Core\People\Defaults;

use App\Core\People\Contracts\WayBack;
use App\Core\People\WayBackFacts;

/** Without the Accounts module no account is switched off. */
final class NoWayBack implements WayBack
{
    public function of(string $userId): ?WayBackFacts
    {
        return null;
    }
}
