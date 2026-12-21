<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

use App\Core\Areas\AreaTree;

/**
 * The booking question of plan-WP-09 decision 24 (b): is this upazila in coverage? Coverage lives on upazilas
 * (decision 22), so a district, a division, an unknown id or a text that is not an id answers false. Read through the
 * bound AreaTree (cached). Used by WP-12 (booking stops outside coverage, PA-20 text from `coverage.outside_text`) and
 * WP-22 (partners).
 */
final readonly class CheckCoverage
{
    public function __construct(private AreaTree $areas) {}

    public function covers(string $upazilaId): bool
    {
        return $this->areas->findUpazila($upazilaId)?->upazila->inCoverage ?? false;
    }
}
