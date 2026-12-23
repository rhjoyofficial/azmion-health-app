<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The consults a doctor's calendar no longer offers and that stand all the same (plan-WP-11 decision 35): coming slots a
 * patient holds or has booked, whose mark says they are not for sale again. This query is the durable list, and the event
 * DoctorScheduleClashFound only a hint to look at it. It never reads who the patient is.
 *
 * @phpstan-type KeptTime array{id: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable, status: string}
 */
final readonly class KeptTimes
{
    public function __construct(private Clock $clock) {}

    /** @return list<KeptTime> soonest first */
    public function of(string $doctorId): array
    {
        /** @var list<object{id: string, starts_at: string, ends_at: string, status: string}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT id, starts_at, ends_at, status FROM slots
             WHERE doctor_id = ?::uuid AND status IN ('held','booked') AND release_to <> 'open' AND starts_at > ?::timestamptz
             ORDER BY starts_at
            SQL, [$doctorId, $this->clock->now()->format('Y-m-d H:i:s.uP')]);

        return array_map(fn (object $row): array => [
            'id' => (string) $row->id,
            'starts_at' => CarbonImmutable::parse($row->starts_at)->utc(),
            'ends_at' => CarbonImmutable::parse($row->ends_at)->utc(),
            'status' => (string) $row->status,
        ], $rows);
    }

    /** @return list<string> */
    public function ids(string $doctorId): array
    {
        return array_column($this->of($doctorId), 'id');
    }
}
