<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Enums\DoctorStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Has another person claimed this BMDC number too (plan-WP-11 decision 8)? Another application that was SENT, or a doctor.
 * A draft is nobody's business yet and an erased one is gone. The page says the bare fact and never whose it is.
 */
final class NumberClash
{
    /** For a WHERE EXISTS: the outer query is on `doctors`. */
    public static function exists(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('doctors as other')
            ->whereColumn('other.bmdc_number_key', 'doctors.bmdc_number_key')->whereColumn('other.id', '<>', 'doctors.id')
            ->whereNull('other.erased_at')->where('other.status', '<>', DoctorStatus::Draft->value);
    }

    /**
     * @param  list<string>  $doctorIds
     * @return list<string> those of them with a clash
     */
    public static function among(array $doctorIds): array
    {
        return $doctorIds === [] ? [] : array_values(DB::table('doctors')->whereIn('doctors.id', $doctorIds)
            ->whereExists(fn (Builder $query) => self::exists($query))->pluck('doctors.id')->all());
    }
}
