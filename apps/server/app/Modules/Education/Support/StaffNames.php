<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Ui\Contracts\AuditActorLabels;

/** The names of the staff on a page of the staff: all of them in one read. Never for a page of a doctor. */
final class StaffNames
{
    public function __construct(private readonly AuditActorLabels $labels) {}

    /**
     * @param  array<array-key, string|null>  $userIds
     * @return array<string, string> by user id; somebody nobody names is not in it
     */
    public function of(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids === []) {
            return [];
        }

        return array_filter(array_combine($ids, $this->labels->labels(array_map(fn (string $id): array => ['user_id' => $id, 'role' => null], $ids))));
    }
}
