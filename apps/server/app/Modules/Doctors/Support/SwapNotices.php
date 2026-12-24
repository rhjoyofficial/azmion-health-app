<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\DateFormat;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * The notices about swap requests (plan-WP-11 decisions 45 and 51), after the commit: when the shift starts and nothing
 * else. Who asked, the note and a reason stay on the pages, where the reader is known.
 */
final class SwapNotices
{
    public const string ASKED = 'doctor.shift_swap_asked';

    public const string ANSWERED = 'doctor.shift_swap_answered';

    public const string DECIDED = 'doctor.shift_swap_decided';

    public const string CLOSED = 'doctor.shift_swap_closed';

    public const string WAITING = 'staff.shift_swap_waiting';

    public static function send(string $key, DutyShift $shift, ?string ...$userIds): void
    {
        $start = DhakaTime::toDhaka($shift->starts_at);
        $values = ['date' => DateFormat::date($start), 'time' => DateFormat::time($start)];
        foreach (array_unique(array_filter($userIds)) as $userId) {
            DoctorNotices::sendAfterCommit($userId, $key, $values);
        }
    }

    /** A request can be decided now: the staff who plan and the supervisor of the shift, never the one who asked. */
    public static function waiting(DutyShift $shift, string $requesterId): void
    {
        $planners = DB::table('users as u')->where('u.account_kind', 'staff')->where('u.status', 'active')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('user_roles as ur')
                ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->whereColumn('ur.user_id', 'u.id')->whereNull('ur.revoked_at')->where('p.key', PermissionKeys::DOCTOR_ROSTER_MANAGE))
            ->orderBy('u.id')->pluck('u.id')->all();
        $supervisor = DB::table('duty_shift_members as m')->join('doctors as d', 'd.id', '=', 'm.doctor_id')
            ->where('m.duty_shift_id', $shift->id)->where('m.role', MemberRole::Supervisor->value)
            ->where('d.status', DoctorStatus::Approved->value)->value('d.user_id');

        self::send(self::WAITING, $shift, ...array_diff([...$planners, $supervisor], [$requesterId]));
    }
}
