<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Notify\Contracts\StillTrue;
use Carbon\CarbonImmutable;

/** Bound for a thing whose messages tell what has happened: that stays true (plan-WP-15 decision 13). */
final class NothingToAsk implements StillTrue
{
    public function isStillTrue(string $id, string $templateKey, ?CarbonImmutable $validUntil): bool
    {
        return true;
    }
}
