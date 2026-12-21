<?php

declare(strict_types=1);

namespace App\Core\DataRights\Defaults;

use App\Core\DataRights\PersonRemovalCheck;

/** The Core default removal check (plan-WP-08 decisions 13 and 49): no live item until a module (WP-12) adds one. */
final class NothingLive implements PersonRemovalCheck
{
    public function liveItems(string $personId): array
    {
        return [];
    }
}
