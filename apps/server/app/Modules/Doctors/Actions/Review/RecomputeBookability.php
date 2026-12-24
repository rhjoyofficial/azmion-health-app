<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Events\DoctorBookabilityChanged;
use App\Modules\Doctors\Support\SpecialityLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * May this doctor be booked (BR-03, plan-WP-11 decision 24)? The only code that sets `doctors.is_bookable` to true; the
 * database can take it away by itself (doctor_credentials_bookable_down) and never gives it.
 *
 * Yes means: approved, not hidden, a verified BMDC registration that ends today (Dhaka) or later, and an active primary
 * speciality. It runs inside every transaction that changes one of these, after the change, and takes the `doctors` row
 * and then the calendar.
 *
 * The slots follow every time, not only when the answer changed: a registration can get another end date while the doctor
 * stays bookable, and the free times after the old end must go or come (decisions 16, 17 and 33).
 *
 * @phpstan-import-type SlotChanges from ReconcileSlots
 */
final class RecomputeBookability
{
    public function __construct(private readonly Clock $clock, private readonly ReconcileSlots $reconcile) {}

    /**
     * @param  bool|null  $was  bookable before the Action began. Give it when the Action changed a credential: the database
     *                          has then already set the column to false. Null: what the row says now.
     * @return array{was: bool, is: bool, slots: SlotChanges}
     */
    public function handle(string $doctorId, ?bool $was = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('RecomputeBookability must run inside the transaction that changed the doctor.');
        }

        // The lock comes first, as a write of its own: the statement that decides then reads what earlier writers committed.
        $row = DB::selectOne('UPDATE doctors SET updated_at = updated_at WHERE id = ?::uuid RETURNING is_bookable', [$doctorId])
            ?? throw new ModelNotFoundException;
        // The speciality stays as it is until the commit; the statement below then reads what a switch wrote before.
        SpecialityLock::primaryIsInUse($doctorId);

        $is = (bool) DB::scalar(<<<'SQL'
            UPDATE doctors d
               SET is_bookable = d.status = 'approved' AND NOT d.is_hidden AND d.erased_at IS NULL
                   AND coalesce(d.credentials_valid_until >= ?::date, false)
                   AND EXISTS (SELECT 1 FROM doctor_specialities l JOIN specialities s ON s.id = l.speciality_id
                                WHERE l.doctor_id = d.id AND l.is_primary AND s.is_active)
             WHERE d.id = ?::uuid
            RETURNING d.is_bookable
            SQL, [DhakaTime::date($this->clock->now()), $doctorId]);

        $was ??= (bool) $row->is_bookable;
        $slots = $this->reconcile->handle($doctorId);
        if ($was !== $is) {
            event(new DoctorBookabilityChanged($doctorId, $is));
        }

        return ['was' => $was, 'is' => $is, 'slots' => $slots];
    }
}
