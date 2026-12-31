<?php

declare(strict_types=1);

namespace App\Modules\Admin\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Report;
use App\Core\Reports\Reports;
use App\Core\Reports\Sight;
use App\Core\Reports\Span;
use App\Models\User;
use App\Modules\Admin\Models\ReportExport;

/** May this person still have this file? Asked when it is made and each time it is taken (plan-WP-24 decision 7). */
final readonly class ReportRights
{
    public function __construct(private Reports $reports) {}

    /** @return array{0: Report, 1: Ask}|null null: not any more */
    public function still(User $user, ReportExport $export): ?array
    {
        $asked = $export->params;
        $report = $this->reports->get((string) $asked['report']);
        $sight = Sight::from((string) $asked['sight']);
        $now = $report?->sight($user);
        // Whoever sees the rows may also have the sums; never the other way round.
        if ($report === null || $user->id !== $export->requested_by || $user->status !== 'active' || ($now !== $sight && $now !== Sight::Rows)
            || ! $user->can(Question::RIGHT) || ! $user->can(Question::EXPORT_RIGHT)) {
            return null;
        }

        return [$report, new Ask($user, $sight, Span::days((string) $asked['from'], (string) $asked['to']), $asked['only'])];
    }
}
