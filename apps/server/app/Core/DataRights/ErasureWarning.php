<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * Something the person should know before they ask for a deletion, but that does not stop it (plan-WP-15 decision 43). Tagged
 * `PersonDataRegistry::WARNINGS`. What it says reaches the login that asks, so it only speaks of what this login knows already.
 */
interface ErasureWarning
{
    /** A short word (`open_complaint`; the page's words are `accounts.data_rights.warning.<word>`), or null. */
    public function warns(string $personId, string $loginId): ?string;
}
