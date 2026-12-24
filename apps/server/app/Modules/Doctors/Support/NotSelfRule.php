<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Foundation\Support\StaffBmdcReader;
use Illuminate\Support\Facades\DB;

/**
 * Nobody decides about themselves (plan-WP-11 decision 21). One person may hold a staff login and a doctor login, so
 * three things are compared: the login itself, the phone number of both logins, and the BMDC number on the staff profile.
 * Every Action the decision names asks this inside its transaction. It cannot see a person with two phone numbers and no
 * BMDC number on the staff profile: for that every approval is told to all admins.
 */
final class NotSelfRule
{
    public function __construct(private readonly StaffBmdcReader $staff) {}

    /** @throws DoctorProblem 403 `own_record` */
    public function assertNotSelf(User $actor, string $doctorId): void
    {
        if ($this->isSelf($actor, $doctorId)) {
            throw new DoctorProblem('own_record', 403);
        }
    }

    public function isSelf(User $actor, string $doctorId): bool
    {
        // A doctor that is not there is a 404 of the caller; nothing is compared with nothing here.
        $doctor = DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->where('d.id', $doctorId)
            ->select(['d.user_id', 'd.bmdc_number_key'])
            ->selectRaw('coalesce(u.phone_hash = (SELECT a.phone_hash FROM users a WHERE a.id = ?), false) AS same_phone', [$actor->id])
            ->firstOrFail();

        if ($doctor->user_id === $actor->id || $doctor->same_phone === true) {
            return true;
        }
        $key = $this->staff->keyFor($actor);

        return $key !== null && $key === $doctor->bmdc_number_key;
    }
}
