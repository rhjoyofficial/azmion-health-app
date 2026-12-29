<?php

declare(strict_types=1);

namespace App\Core\Notify\Contracts;

use App\Core\Notify\MessageAbout;

/**
 * Is this login still in the circle (plan-WP-15 decision 9)? Asked at every try, a moment before the message leaves, inside the
 * transaction that holds its row: read only, take no lock, and read the state of now, nothing kept from before.
 *
 * The module that owns the circle binds its answer in a provider: `AskAgain::circle(Circle::Side, fn () => ...)`. A circle that
 * nobody answers for sends nothing.
 */
interface MayStillHear
{
    public function mayStillHear(string $userId, ?string $personId, ?MessageAbout $about): bool;
}
