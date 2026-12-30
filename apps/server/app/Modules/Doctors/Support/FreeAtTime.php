<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Database\Casts\PgArray;
use App\Modules\Doctors\Contracts\SlotOffer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Which other doctors have a free time at exactly this moment, in this field and of this type (plan-WP-19 decision 16; index
 * `slots_open_at_index`). A time inside a leave is not `open`, so nobody who is away stands here, and ListedDoctors leaves out whoever
 * may not be booked. SlotDesk::hold() asks the same again when one is chosen.
 */
final class FreeAtTime
{
    public function __construct(private readonly ListedDoctors $listed) {}

    /**
     * @param  'video'|'audio'  $mode
     * @param  list<string>  $except  doctor ids
     * @param  string|null  $after  the last doctor of the page before
     * @return list<SlotOffer> by the name of the doctor
     */
    public function of(string $specialityId, CarbonImmutable $startsAt, string $mode, array $except, ?string $after, int $limit): array
    {
        [$listed, $values] = $this->listed->rule();
        $rows = DB::select('SELECT '.FreeSlots::COLUMNS." FROM slots s JOIN doctors d ON d.id = s.doctor_id
             WHERE s.speciality_id = ?::uuid AND s.starts_at = ?::timestamptz AND s.status = 'open' AND s.modes @> ARRAY[?]::text[] AND {$listed}
               AND s.doctor_id <> ALL (?::uuid[]) AND (?::uuid IS NULL OR (d.full_name, d.id) > (SELECT l.full_name, l.id FROM doctors l WHERE l.id = ?::uuid))
             ORDER BY d.full_name, d.id LIMIT ?::int",
            [$specialityId, FreeSlots::text($startsAt), $mode, ...$values, PgArray::literal($except), $after, $after, $limit]);

        return array_map(FreeSlots::offer(...), array_values($rows));
    }
}
