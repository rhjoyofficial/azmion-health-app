<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\PersonRemovalCheck;

/** A dependant whom a partner still works for is not taken out of the family: the order is cancelled or over first. */
final readonly class LiveOrderRemoval implements PersonRemovalCheck
{
    public function __construct(private LiveOrders $live) {}

    public function liveItems(string $personId): array
    {
        return $this->live->hasAny($personId) ? [LiveOrders::WORD] : [];
    }
}
