<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A seat whose doctor cannot work is an empty seat: DoctorsOnDuty would never find that doctor. Who is missing on a shift is
 * therefore asked here and not by counting names. The reasons are for operations only: a supervisor is a colleague and never
 * reads them (see SeatRules).
 */
final class WorkingSeats
{
    public const string NOT_APPROVED = 'not_approved';

    public const string CREDENTIALS_END = 'credentials_end';

    public const string LOGIN_LOCKED = 'login_locked';

    public function __construct(private readonly Clock $clock) {}

    /**
     * The seats in use whose doctor cannot work on that shift, by member id. One query for all shifts. A shift that is over
     * has no such seat: what was, was.
     *
     * @param  Collection<int, DutyShift>  $shifts  with their members
     * @return array<string, self::*>
     */
    public function problems(Collection $shifts): array
    {
        $open = $shifts->filter(fn (DutyShift $shift): bool => $this->isOpen($shift));
        $ids = $open->flatMap(fn (DutyShift $shift) => $shift->members->whereNull('checked_out_at')->pluck('doctor_id'))->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $doctors = DB::table('doctors as d')->join('users as u', 'u.id', '=', 'd.user_id')->whereIn('d.id', $ids)
            ->get(['d.id', 'd.status', 'd.erased_at', 'd.credentials_valid_until', 'u.status as login'])->keyBy('id');

        $problems = [];
        foreach ($open as $shift) {
            // As in SeatRules: a shift that ends at midnight has its last day before that midnight.
            $lastDay = DhakaTime::date($shift->ends_at->subMicrosecond());
            foreach ($shift->members->whereNull('checked_out_at') as $seat) {
                $doctor = $doctors->get($seat->doctor_id);
                $problem = match (true) {
                    $doctor === null, $doctor->status !== DoctorStatus::Approved->value, $doctor->erased_at !== null => self::NOT_APPROVED,
                    $doctor->credentials_valid_until === null, (string) $doctor->credentials_valid_until < $lastDay => self::CREDENTIALS_END,
                    $doctor->login !== 'active' => self::LOGIN_LOCKED,
                    default => null,
                };
                if ($problem !== null) {
                    $problems[$seat->id] = $problem;
                }
            }
        }

        return $problems;
    }

    /**
     * The roles nobody on this shift can fill, the supervisor first.
     *
     * @param  array<string, self::*>  $problems  of problems()
     * @return list<value-of<MemberRole>>
     */
    public function lacks(DutyShift $shift, array $problems): array
    {
        if (! $this->isOpen($shift)) {
            return [];
        }
        $filled = $shift->members->whereNull('checked_out_at')->reject(fn ($seat): bool => isset($problems[$seat->id]))->pluck('role')->all();

        return array_values(array_diff([MemberRole::Supervisor->value, MemberRole::DutyDoctor->value], $filled));
    }

    private function isOpen(DutyShift $shift): bool
    {
        return in_array($shift->status, [ShiftStatus::Planned->value, ShiftStatus::Active->value], true) && $shift->ends_at > $this->clock->now();
    }
}
