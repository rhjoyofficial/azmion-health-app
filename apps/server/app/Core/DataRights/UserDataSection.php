<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * The data of a login that has no person: a doctor (WP-11), later a staff or partner user (plan-WP-08 decision 31,
 * hand-over 8.1 of plan-WP-11). Tagged `PersonDataRegistry::USER_SECTIONS`. A user section returns an array and
 * nothing, on purpose unlike a person section; the export and erasure runs of WP-08 never call one, its own work
 * package's Actions and the retention sweep of WP-25 do. WP-08 registers none.
 */
interface UserDataSection
{
    public function key(): string;

    /** @return list<string> the tables this section claims (map rows of subject `user`) */
    public function tables(): array;

    /** @return array<string, mixed> */
    public function exportForUser(string $userId): array;

    public function eraseForUser(string $userId, ErasureRun $run): void;
}
