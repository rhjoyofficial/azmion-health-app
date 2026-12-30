<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An entry of the line as the duty doctor names it who was asked about it. Whoever has no seat on the shift of the offer gets the 404 of
 * an unknown id. A colleague of the shift gets the entry, and the Action then says that the offer is not theirs any more: the one who
 * was too late cannot be told from the one who is asked now, once the offer has moved on.
 */
final class OwnOffer
{
    /** @return array{0: string, 1: QueueEntry} the doctor behind the login, and the entry as it was read without a lock */
    public function open(User $user, string $entryId): array
    {
        $doctorId = ApprovedDoctor::idOf($user);
        $entry = $doctorId !== null && Str::isUuid($entryId) ? QueueEntry::query()->find($entryId) : null;
        if ($doctorId === null || $entry === null || $entry->duty_shift_id === null || ! DB::table('duty_shift_members')
            ->where('duty_shift_id', $entry->duty_shift_id)->where('doctor_id', $doctorId)->where('role', 'duty_doctor')->exists()) {
            throw new NotFoundHttpException;
        }

        return [$doctorId, $entry];
    }
}
