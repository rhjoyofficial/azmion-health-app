<?php

declare(strict_types=1);

namespace App\Core\People\Defaults;

use App\Core\People\Contracts\SwitchedOffPeople;

/** Without the Accounts module there are no people and no deletions, so nobody is switched off. */
final class NobodyOff implements SwitchedOffPeople
{
    public function isOff(string $personId): bool
    {
        return false;
    }
}
