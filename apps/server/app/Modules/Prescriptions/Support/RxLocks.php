<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one order of the locks of this module (plan-WP-17 "Lock order"): person, booking, consult, prescription, its versions by number. Each one is
 * a write that changes nothing and not FOR UPDATE: a lock alone lets the other side go on with an old snapshot at REPEATABLE READ. The
 * login (StillSignedIn) stands between the person and the consult; the caller asks it there.
 */
final class RxLocks
{
    public function __construct(private readonly ConsultStates $consults) {}

    public function person(string $personId): void
    {
        $this->hold('persons', $personId);
    }

    /** Before the consult: a refund writes this row. */
    public function booking(string $bookingId): void
    {
        $this->hold('bookings', $bookingId);
    }

    public function consult(string $consultId): ConsultState
    {
        $this->hold('consults', $consultId);

        return $this->consults->get($consultId);
    }

    /** The prescription and every version of it, read again behind the locks. */
    public function prescription(string $prescriptionId): Prescription
    {
        $this->hold('prescriptions', $prescriptionId);
        foreach (PrescriptionVersion::query()->where('prescription_id', $prescriptionId)->orderBy('version_no')->pluck('id') as $id) {
            $this->hold('prescription_versions', (string) $id);
        }

        return Prescription::query()->with('versions')->findOrFail($prescriptionId);
    }

    private function hold(string $table, string $id): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('a lock holds only inside a transaction');
        }
        DB::update("UPDATE {$table} SET updated_at = updated_at WHERE id = ?", [$id]);
    }
}
