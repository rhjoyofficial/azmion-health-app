<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Models\ReportExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** @implements Scope<ReportExport> */
final class OnlyReports implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where('kind', ReportExport::KIND);
    }
}
