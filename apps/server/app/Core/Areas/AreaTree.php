<?php

declare(strict_types=1);

namespace App\Core\Areas;

/**
 * The read side of the areas (shared base of WP-08 and WP-09; plan-WP-09 decision 24): the division > district >
 * upazila tree, and one upazila with the district and division above it. Read-only: every area write is WP-09's.
 *
 * Every picker and every "which upazila is this" question reads areas through this contract, never the table.
 * The tree lists EVERY upazila, in coverage or not, each with its flag: a person outside coverage still picks their
 * upazila (BR-14, PA-20), so a picker never filters by coverage. Coverage is a booking question (WP-09
 * `CheckCoverage`), not a listing question.
 *
 * Core binds `PlainAreaTree` (one query a call, nothing cached). WP-09 binds its cached reader in front and changes
 * nothing here.
 */
interface AreaTree
{
    /**
     * The divisions in the order of `sort`, each with its districts, each with its upazilas. The country row and the
     * unions are not part of it.
     *
     * @return list<AreaNode>
     */
    public function tree(): array;

    /**
     * The upazila with this id, with its district and its division; null when the id is not an upazila's (another
     * level, unknown, or not an id at all). Each of the three nodes comes without children.
     */
    public function findUpazila(string $id): ?UpazilaPlace;
}
