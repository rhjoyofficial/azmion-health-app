<?php

declare(strict_types=1);

namespace App\Core\Ledger;

use Carbon\CarbonImmutable;

/** What one entry did to the account of one owner, for a module that may not name an entry of the ledger. */
final readonly class OwnerMove
{
    /** @param int $taka on the normal side of the account: above 0 it grew, below it shrank */
    public function __construct(
        public string $id,
        public EntryKind $kind,
        public string $sourceType,
        public int $taka,
        public CarbonImmutable $at,
    ) {}
}
