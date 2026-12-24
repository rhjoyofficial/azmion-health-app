<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\DoctorDisplayName;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The parts of a shift that DC-18, AD-14 and the duty tab of AD-12 show alike. */
final class RosterView
{
    public function __construct(
        private readonly DoctorDisplayName $names,
        private readonly Clock $clock,
    ) {}

    /** The Monday of the week in the address, or of this week when there is none (or it is no day). */
    public function monday(Request $request): string
    {
        $asked = $request->query('week');
        $day = is_string($asked) && preg_match('/\A(20\d\d)-(\d\d)-(\d\d)\z/', $asked, $d) === 1 && checkdate((int) $d[2], (int) $d[3], (int) $d[1])
            ? CarbonImmutable::parse($asked, 'UTC')
            : CarbonImmutable::parse(DhakaTime::date($this->clock->now()), 'UTC');

        return $day->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }

    /** @return array{monday: string, previousUrl: string, nextUrl: string} */
    public function week(string $path, string $monday): array
    {
        $url = fn (int $days): string => PublicUrl::to($path.'?week='.CarbonImmutable::parse($monday, 'UTC')->addDays($days)->toDateString());

        return ['monday' => $monday, 'previousUrl' => $url(-7), 'nextUrl' => $url(7)];
    }

    /**
     * The shifts that touch the week, soonest first: one that runs over Sunday midnight is in both weeks.
     *
     * @param  Builder<DutyShift>  $query
     * @return Collection<int, DutyShift>
     */
    public function shifts(Builder $query, string $monday): Collection
    {
        $first = DhakaTime::dayStart($monday);
        $end = DhakaTime::dayEnd(CarbonImmutable::parse($monday, 'UTC')->addDays(6)->toDateString());

        return $query->where('ends_at', '>', $first->format('Y-m-d H:i:sP'))->where('starts_at', '<', $end->format('Y-m-d H:i:sP'))
            ->with(['speciality', 'members'])->orderBy('starts_at')->orderBy('id')->get();
    }

    /** @return array{id: string, kind: string, speciality: array{bn: string, en: string}|null, startsAt: string, endsAt: string, status: string} */
    public function facts(DutyShift $shift): array
    {
        return [
            'id' => $shift->id,
            'kind' => $shift->kind,
            'speciality' => $shift->speciality === null ? null : ['bn' => $shift->speciality->name_bn, 'en' => $shift->speciality->name_en],
            'startsAt' => self::iso($shift->starts_at),
            'endsAt' => self::iso($shift->ends_at),
            'status' => $shift->status,
        ];
    }

    public static function iso(CarbonImmutable $at): string
    {
        return DhakaTime::toDhaka($at)->toIso8601String();
    }

    public static function version(DutyShift $shift): string
    {
        return (string) ETag::of('duty_shifts', $shift->id);
    }

    /** Whether seats may still come and go: not cancelled and not over, by the clock. */
    public function isOpen(DutyShift $shift): bool
    {
        return ! in_array($shift->status, [ShiftStatus::Cancelled->value, ShiftStatus::Closed->value], true) && $shift->ends_at > $this->clock->now();
    }

    public function hasStarted(DutyShift $shift): bool
    {
        return $shift->starts_at <= $this->clock->now();
    }

    /**
     * The seats that are in use, the supervisor first. A seat that a planner ended while the shift ran is not shown.
     *
     * @return Collection<int, DutyShiftMember>
     */
    public function seats(DutyShift $shift): Collection
    {
        return $shift->members
            ->filter(fn (DutyShiftMember $seat): bool => $seat->checked_out_at === null || $shift->status === ShiftStatus::Closed->value)
            ->sortBy(fn (DutyShiftMember $seat): string => ($seat->role === MemberRole::Supervisor->value ? '0' : '1').$seat->id)->values();
    }

    /**
     * Title and full name, by doctor id.
     *
     * @param  array<array-key, string>  $doctorIds
     * @return array<string, string>
     */
    public function names(array $doctorIds): array
    {
        $users = DB::table('doctors')->whereIn('id', array_unique($doctorIds))->pluck('user_id', 'id')->all();
        $names = $this->names->namesFor(array_values($users));

        return array_map(fn (string $userId): string => $names[$userId] ?? '', $users);
    }

    /**
     * Who may be named for a seat: holds the role, approved, registration in date. Never narrowed by other shifts or
     * bookings, because that would tell them.
     *
     * @param  list<MemberRole>  $roles
     * @param  string|null  $until  the Dhaka day the registration has to last to; today when there is none
     * @return list<array{doctorId: string, name: string, roles: list<string>}> by name
     */
    public function choices(array $roles, ?string $exceptDoctorId = null, ?string $until = null): array
    {
        if ($roles === []) {
            return [];
        }
        $codes = [];
        foreach ($roles as $role) {
            $codes[$role->roleCode()] = $role->value;
        }
        $rows = DB::table('doctors as d')->join('user_roles as g', 'g.user_id', '=', 'd.user_id')->join('roles as r', 'r.id', '=', 'g.role_id')
            ->where('d.status', DoctorStatus::Approved->value)->whereNull('d.erased_at')
            ->where('d.credentials_valid_until', '>=', $until ?? DhakaTime::date($this->clock->now()))
            ->whereNull('g.revoked_at')->whereIn('r.code', array_keys($codes))
            ->when($exceptDoctorId !== null, fn ($q) => $q->where('d.id', '<>', $exceptDoctorId))
            ->orderBy('r.code')->get(['d.id', 'r.code'])->groupBy('id');
        $names = $this->names(array_map(strval(...), $rows->keys()->all()));

        return array_values($rows->map(fn (Collection $held, string $doctorId): array => [
            'doctorId' => $doctorId, 'name' => $names[$doctorId] ?? '',
            'roles' => array_values(array_unique($held->map(fn (object $row): string => $codes[$row->code])->all())),
        ])->sortBy('name')->all());
    }
}
