<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Enums\SlotStatus;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/** The times on sale that a publish would take away (plan-WP-11 decision 41): "this removes 6 free times of Dr X". */
final class FreeTimes
{
    public function __construct(private readonly DoctorDisplayName $names) {}

    /** @return list<array{doctorName: string, count: int}> only doctors who lose any, by name */
    public function inside(DutyShift $shift): array
    {
        return $this->insideEach([$shift->id])[$shift->id] ?? [];
    }

    /**
     * @param  list<string>  $shiftIds
     * @return array<string, list<array{doctorName: string, count: int}>> by shift id; a shift that takes nothing is not in it
     */
    public function insideEach(array $shiftIds): array
    {
        $rows = DB::table('duty_shifts as s')->join('duty_shift_members as m', 'm.duty_shift_id', '=', 's.id')->join('doctors as d', 'd.id', '=', 'm.doctor_id')
            ->join('slots as t', fn (JoinClause $on) => $on->on('t.doctor_id', '=', 'm.doctor_id')->where('t.status', SlotStatus::Open->value)
                ->whereRaw('t.during && tstzrange(s.starts_at, s.ends_at)'))
            ->whereIn('s.id', $shiftIds)->groupBy('s.id', 'd.user_id')->selectRaw('s.id, d.user_id, count(*) AS free')->get();
        $names = $this->names->namesFor(array_values($rows->pluck('user_id')->unique()->all()));

        $lists = [];
        foreach ($rows->map(fn (object $row): array => [(string) $row->id, $names[$row->user_id] ?? '', (int) $row->free])->sortBy(1) as [$shiftId, $name, $count]) {
            $lists[$shiftId][] = ['doctorName' => $name, 'count' => $count];
        }

        return $lists;
    }
}
