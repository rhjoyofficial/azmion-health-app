<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use Illuminate\Support\Facades\DB;

/**
 * The steps before every write to a shift's times or members, draft or published (plan-WP-11 decision 41):
 *
 *   1. read who is on the shift, without a lock;
 *   2. take the calendar of each of them (and of a doctor who is being added) in id order;
 *   3. lock the shift row;
 *   4. read who is on the shift AGAIN: another list than the one the locks were taken for is a stale write.
 *
 * Without step 4 a swap that commits in between would leave the new doctor with free times inside the shift. Every member
 * change ends with touch(), so an edit from an older page is stale by itself.
 *
 * For a published shift the Action then runs ReconcileSlots for each doctor whose hours changed (the one who left too).
 */
final class ShiftLock
{
    /**
     * For a times edit, a member added or removed, publish, cancel: with the version of the shift the page showed.
     *
     * @param  list<string>  $joining  doctors who are about to get a seat
     * @return list<string> the doctors on the shift now, in id order
     *
     * @throws StaleWrite
     */
    public static function take(string $shiftId, ?string $version, array $joining = []): array
    {
        $members = self::members($shiftId);
        CalendarLock::takeAll([...$members, ...$joining]);
        ETag::check('duty_shifts', $shiftId, $version);

        return self::sameMembers($shiftId, $members);
    }

    /**
     * For a swap approval: the calendars of the two doctors it moves, then the shift row by a no-op UPDATE, with no version
     * from a page. The caller checks on the locked rows that the shift has not started and that the seat is still there.
     *
     * @return list<string> the doctors on the shift now, in id order
     *
     * @throws StaleWrite when the shift is gone
     */
    public static function takeForSwap(string $shiftId, string $fromDoctorId, string $toDoctorId): array
    {
        CalendarLock::takeAll([$fromDoctorId, $toDoctorId]);
        self::lockRow($shiftId);

        return self::members($shiftId);
    }

    /**
     * For "mark as left": the doctor's calendar, then every shift that has not ended and on which the doctor has a seat that
     * was not ended, in id order. No seat of the doctor can come or go after it: every member change takes this calendar first.
     *
     * @return list<string> the shift ids, in id order (cancelled shifts are left out)
     */
    public static function takeSeatsOf(string $doctorId): array
    {
        CalendarLock::take($doctorId);

        $now = app(Clock::class)->now()->format('Y-m-d H:i:s.uP');
        $shiftIds = array_column(DB::select(<<<'SQL'
            SELECT s.id FROM duty_shift_members m JOIN duty_shifts s ON s.id = m.duty_shift_id
             WHERE m.doctor_id = ?::uuid AND m.checked_out_at IS NULL AND s.ends_at > ?::timestamptz AND s.status <> 'cancelled' ORDER BY s.id
            SQL, [$doctorId, $now]), 'id');
        foreach ($shiftIds as $shiftId) {
            self::lockRow($shiftId);
        }

        return $shiftIds;
    }

    /**
     * For a doctor who is stopped: the shifts whose seats lose their doctor, before the seats (decision 31). Two doctors of
     * one shift who are stopped at the same moment meet here (EmptySeats).
     *
     * @param  list<string>  $shiftIds
     */
    public static function takeRows(array $shiftIds): void
    {
        $shiftIds = array_unique($shiftIds);
        sort($shiftIds);
        foreach ($shiftIds as $shiftId) {
            self::lockRow($shiftId);
        }
    }

    /** After every change of a member or of the times: the shift gets a new version, so an older page is refused. */
    public static function touch(string $shiftId): string
    {
        return ETag::touch('duty_shifts', $shiftId);
    }

    /** @return list<string> in id order */
    private static function members(string $shiftId): array
    {
        return array_column(DB::select('SELECT doctor_id FROM duty_shift_members WHERE duty_shift_id = ?::uuid ORDER BY doctor_id', [$shiftId]), 'doctor_id');
    }

    /**
     * @param  list<string>  $lockedFor
     * @return list<string>
     */
    private static function sameMembers(string $shiftId, array $lockedFor): array
    {
        $members = self::members($shiftId);

        return $members === $lockedFor ? $members : throw new StaleWrite;
    }

    /** A no-op UPDATE and not FOR UPDATE: only a write makes the later one fail above READ COMMITTED. */
    private static function lockRow(string $shiftId): void
    {
        if (DB::update('UPDATE duty_shifts SET updated_at = updated_at WHERE id = ?::uuid', [$shiftId]) === 0) {
            throw new StaleWrite;
        }
    }
}
