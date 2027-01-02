<?php

declare(strict_types=1);

namespace App\Core\People\Defaults;

use App\Core\People\Contracts\Households;

/** Without the Accounts module there are no families: each login is a household of its own. */
final class EverybodyAlone implements Households
{
    public function of(array $logins): array
    {
        return array_combine($logins, $logins);
    }

    public function isClose(string $login, array $others): bool
    {
        return in_array($login, $others, true);
    }
}
