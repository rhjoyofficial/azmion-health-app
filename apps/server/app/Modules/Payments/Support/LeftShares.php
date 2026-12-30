<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\DoctorEarning;
use Illuminate\Database\Eloquent\Builder;

/** The shares that nobody earned, oldest first: the doctor did not come, and the refund rule left something. LeftShare is their way out. */
final class LeftShares
{
    /** @return list<DoctorEarning> */
    public function first(int $limit): array
    {
        return array_values($this->query()->orderBy('needs_decision_at')->orderBy('id')->limit($limit)->get()->all());
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    /** @return Builder<DoctorEarning> written as in `doctor_earnings_needs_decision_index` */
    public function query(): Builder
    {
        return DoctorEarning::query()->whereNotNull('needs_decision_at')->whereNull('released_at')->whereNull('release_at')->whereColumn('share_taka', '>', 'clawed_back_taka');
    }
}
