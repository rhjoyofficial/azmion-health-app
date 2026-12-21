<?php

declare(strict_types=1);

namespace App\Core\DataRights;

/**
 * One module's part of a person's data (plan-WP-08 decision 31): what it exports and how it erases. Registered with
 * `$app->tag([...], PersonDataRegistry::SECTIONS)`. `tables()` names the tables whose map rows it claims; every
 * implemented row of database/data/person-data-map.php is claimed by exactly one section (PersonDataMapTest).
 */
interface PersonDataSection
{
    /** A plain key such as `accounts.profile`; the map's `export` field names it. */
    public function key(): string;

    /** @return list<string> the tables this section claims */
    public function tables(): array;

    public function export(string $personId, ExportBundle $bundle): void;

    /** Runs inside the erasure's transaction; files go to the report's caller, deleted after commit. */
    public function erase(string $personId, ErasureContext $ctx): ErasureReport;
}
