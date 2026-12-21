<?php

declare(strict_types=1);

namespace App\Core\DataRights\Defaults;

use App\Core\DataRights\ErasureBlocker;

/** The Core default blocker (plan-WP-08 decision 33): nothing keeps a person's data until a module says so. */
final class NoBlockers implements ErasureBlocker
{
    public function blocks(string $personId): ?string
    {
        return null;
    }
}
