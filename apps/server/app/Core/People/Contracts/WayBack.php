<?php

declare(strict_types=1);

namespace App\Core\People\Contracts;

use App\Core\People\WayBackFacts;

/**
 * What the sign-in gate of a switched-off account tells its owner (plan-WP-08 decision 51). Foundation runs the sign-in and
 * may not read the Accounts tables, so it asks here. Ask only for somebody who has given the phone code AND the PIN.
 */
interface WayBack
{
    /** Null for an account that is not switched off. */
    public function of(string $userId): ?WayBackFacts;
}
