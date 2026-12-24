<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * A module's reason to keep a person's data now (plan-WP-08 decision 33): an erasure runs only when every registered
 * blocker answers null. Tagged `PersonDataRegistry::BLOCKERS`; WP-12 adds "live booking", WP-13 "open wallet balance or
 * due". The Core default, Defaults\NoBlockers, answers null.
 */
interface ErasureBlocker
{
    /** A short data-type word (`live_booking`) when the person's data must stay now, else null. */
    public function blocks(string $personId): ?string;
}
