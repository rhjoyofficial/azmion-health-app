<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DutyMove;
use App\Modules\Doctors\Support\EmptySeats;
use App\Modules\Doctors\Support\ShiftLock;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * What happens whenever a doctor loses the right to work: suspended, a registration that ended, or left (plan-WP-11
 * decision 23). Nothing can be booked, the doctor is off duty in every live shift, the times patients hold are told, and
 * operations learn once that a published shift has nobody for a seat now.
 *
 * EVERY seat of the doctor's live shifts is written, also the ones that are `off` already: a doctor who is going on duty in
 * another transaction holds that row or waits for it, so one of the two always sees the other.
 *
 * @phpstan-import-type SlotChanges from ReconcileSlots
 */
final class TakeWorkAway
{
    public function __construct(private readonly Clock $clock, private readonly RecomputeBookability $recompute, private readonly DutyMove $duty, private readonly EmptySeats $empty) {}

    /**
     * Inside the transaction that changed the doctor, after the change; the caller holds the `doctors` row.
     *
     * @param  bool  $was  bookable before the change
     * @param  string  $cause  one of DoctorScheduleClashFound::CAUSES; the reason of the duty change as well
     * @param  list<array{shiftId: string, role: string}>|null  $lost  the seats this change empties; null: those the doctor has now
     * @return array{was: bool, is: bool, slots: SlotChanges}
     */
    public function handle(string $doctorId, string $cause, bool $was, ?User $actor = null, ?array $lost = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('TakeWorkAway must run inside the transaction that changed the doctor.');
        }
        $changes = $this->recompute->handle($doctorId, $was);

        $lost ??= $this->empty->of($doctorId);
        ShiftLock::takeRows(array_column($lost, 'shiftId'));

        $seats = array_column(DB::select(<<<'SQL'
            SELECT m.id FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE m.doctor_id = ?::uuid AND s.published_at IS NOT NULL AND s.status IN ('planned','active') ORDER BY m.id
            SQL, [$doctorId]), 'id');
        $now = $this->clock->now()->format('Y-m-d H:i:s.uP');
        foreach ($seats as $seatId) {
            DB::update('UPDATE duty_shift_members SET updated_at = ? WHERE id = ?::uuid', [$now, $seatId]);
            $seat = DutyShiftMember::query()->whereKey($seatId)->first();
            if ($seat !== null && $seat->availability !== DutyAvailability::Off->value) {
                $this->duty->to($seat, DutyAvailability::Off, $cause, $actor);
            }
        }
        ScheduleClash::tell($doctorId, $cause, $changes);
        $this->empty->tell($lost);

        return $changes;
    }
}
