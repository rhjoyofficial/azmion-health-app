<?php

declare(strict_types=1);

namespace App\Modules\Payments\Reports;

use App\Core\Reports\Ask;
use App\Core\Reports\Column;
use App\Core\Reports\Report;
use App\Core\Reports\Sight;
use App\Core\Reports\Unit;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Payments\Contracts\MoneyFigures;

/** What went back to patients and why, by day (plan-WP-24 decision 6). Its sum is the "given back" of the money report. */
final readonly class RefundsReport implements Report
{
    public function __construct(private PermissionSet $permissions, private MoneyFigures $books) {}

    public function key(): string
    {
        return 'refunds';
    }

    public function sight(User $user): ?Sight
    {
        return Sight::of($this->permissions->rolesFor($user), ['FIN', 'ADM'], []);
    }

    public function narrows(Sight $sight): array
    {
        return [];
    }

    public function columns(Sight $sight): array
    {
        return [new Column('day', Unit::Day), new Column('reason'), new Column('back', Unit::Taka, adds: true)];
    }

    public function rows(Ask $ask): iterable
    {
        foreach ($this->books->backByReason($ask->span) as $row) {
            yield ['day' => $row['day'], 'reason' => Words::get('reports.reason.'.($row['reason'] ?? 'none')), 'back' => $row['backTaka']];
        }
    }

    public function sums(Ask $ask): array
    {
        return ['back' => $this->books->of($ask->span)->backTaka];
    }
}
