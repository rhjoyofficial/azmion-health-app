<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Time\Clock;
use App\Modules\Payments\Models\FeeSchedule;
use App\Modules\Payments\Support\FeeKey;
use App\Modules\Payments\Support\FeeRowProps;
use App\Modules\Payments\Support\FeeRows;
use Illuminate\Database\Eloquent\Builder;

/**
 * The prices in force and the ones that wait for their day (plan-WP-11 decisions 26 and 29), for the two fee tabs, as rows
 * of a page by speciality. What has ended is history and is not listed here.
 *
 * @phpstan-import-type FeeRow from FeeRowProps
 */
final class ListFees
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * The prices of these specialities themselves; by kind and mode, the one in force before the waiting one.
     *
     * @param  list<string>  $specialityIds
     * @return array<string, list<FeeRow>> by speciality id
     */
    public function ofSpecialities(array $specialityIds): array
    {
        return $this->rows(FeeSchedule::query()->whereNull('doctor_id')->whereIn('speciality_id', $specialityIds),
            fn (FeeSchedule $fee): string => "/admin/specialities/{$fee->speciality_id}");
    }

    /**
     * The own prices of one doctor.
     *
     * @return array<string, list<FeeRow>> by speciality id
     */
    public function ofDoctor(string $doctorId, bool $mayWithdraw): array
    {
        return $this->rows(FeeSchedule::query()->where('doctor_id', $doctorId), fn (): ?string => $mayWithdraw ? "/admin/doctors/{$doctorId}" : null);
    }

    /**
     * @param  Builder<FeeSchedule>  $fees
     * @param  callable(FeeSchedule): (string|null)  $owner  the address of the record a price belongs to; null: no withdrawing
     * @return array<string, list<FeeRow>>
     */
    private function rows(Builder $fees, callable $owner): array
    {
        $now = $this->clock->now();
        $order = fn (string $column, array $values): string => "array_position(ARRAY['".implode("','", $values)."'], {$column})";
        $rows = [];
        foreach ($fees->whereRaw('(valid_to IS NULL OR valid_to > ?::timestamptz)', [FeeRows::text($now)])
            ->orderByRaw($order('booking_kind', FeeKey::KINDS))->orderByRaw($order('mode', FeeKey::MODES))->orderBy('valid_from')->get() as $fee) {
            $rows[$fee->speciality_id][] = FeeRowProps::of($fee, $now, $owner($fee));
        }

        return $rows;
    }
}
