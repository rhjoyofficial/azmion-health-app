<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Tells operations, once for one event, that a published shift lost its last working duty doctor or its supervisor: somebody
 * was suspended, a registration ended, a doctor left, or a supervisor took the last one off. The shift that starts first is
 * named; the roster shows them all.
 */
final class EmptySeats
{
    public function __construct(private readonly Clock $clock, private readonly WorkingSeats $working) {}

    /**
     * The seats of this doctor that somebody counts on: in use, on a published shift that is not over. Asked before the change
     * when the change takes the seats themselves away.
     *
     * @return list<array{shiftId: string, role: string}>
     */
    public function of(string $doctorId): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT m.duty_shift_id, m.role FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE m.doctor_id = ?::uuid AND m.checked_out_at IS NULL
               AND s.published_at IS NOT NULL AND s.status IN ('planned','active') AND s.ends_at > ?::timestamptz
            SQL, [$doctorId, $this->clock->now()->format('Y-m-d H:i:s.uP')]);

        return array_map(fn (stdClass $row): array => ['shiftId' => (string) $row->duty_shift_id, 'role' => (string) $row->role], array_values($rows));
    }

    /**
     * As late as possible in the transaction of the change. Two changes on one shift wait for each other here, so the second
     * one sees the first; without that both would find the other doctor still there, and nobody would be told.
     *
     * @param  list<array{shiftId: string, role: string}>  $lost  the seats that lost their doctor
     */
    public function tell(array $lost): void
    {
        if ($lost === []) {
            return;
        }
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [OperationsNotices::SEAT_EMPTY]);

        $shifts = DutyShift::query()->whereKey(array_unique(array_column($lost, 'shiftId')))->with('members')->orderBy('starts_at')->orderBy('id')->get();
        $problems = $this->working->problems($shifts);
        $first = $shifts->first(function (DutyShift $shift) use ($lost, $problems): bool {
            $lacks = $this->working->lacks($shift, $problems);

            return array_any($lost, fn (array $seat): bool => $seat['shiftId'] === $shift->id && in_array($seat['role'], $lacks, true));
        });
        if ($first !== null) {
            OperationsNotices::seatEmpty($first);
        }
    }
}
