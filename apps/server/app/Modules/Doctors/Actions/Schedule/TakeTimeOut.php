<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The doctor of this one time cannot come (plan-WP-19 decision 13): a leave for exactly this time, before anything else happens to its
 * booking. So the time is not sold again when the booking lets go of it, and CannotCome says yes. A time that lies in a leave or a block
 * already needs nothing. Inside the transaction of the caller, who has locked the calendar before any slot.
 */
final readonly class TakeTimeOut
{
    public function __construct(private AddScheduleException $add) {}

    /** @throws DoctorProblem starts_in_past (422), too_many (409) */
    public function handle(string $slotId, User $actor): void
    {
        /** @var stdClass $slot */
        $slot = DB::table('slots as s')->join('doctors as d', 'd.id', '=', 's.doctor_id')->where('s.id', $slotId)
            ->select(['s.doctor_id', 's.starts_at', 's.ends_at', 'd.status'])->sole();
        CalendarLock::take($slot->doctor_id);
        $isOut = DB::table('schedule_exceptions')->where('doctor_id', $slot->doctor_id)->whereIn('kind', [ExceptionKind::Leave->value, ExceptionKind::Blocked->value])
            ->where('starts_at', '<=', $slot->starts_at)->where('ends_at', '>=', $slot->ends_at)->exists();
        // Whoever has left us has no calendar any more, and nothing of theirs is sold.
        if ($isOut || ! in_array($slot->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
            return;
        }

        $this->add->handle($slot->doctor_id, [
            'kind' => ExceptionKind::Leave, 'starts_at' => CarbonImmutable::parse($slot->starts_at)->utc(), 'ends_at' => CarbonImmutable::parse($slot->ends_at)->utc(),
            'note' => null, 'slot_minutes' => null, 'modes' => null, 'speciality_id' => null,
        ], $actor);
    }
}
