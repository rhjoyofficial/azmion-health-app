<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * What stops a family manager from removing a dependant now (plan-WP-08 decisions 13 and 49): a live item of another
 * module, such as a booking still to happen (WP-12). Tagged `PersonDataRegistry::REMOVAL_CHECKS`; the Core default,
 * Defaults\NothingLive, has none.
 */
interface PersonRemovalCheck
{
    /** @return list<string> short data-type words of the live items, empty when removal may go ahead */
    public function liveItems(string $personId): array;
}
