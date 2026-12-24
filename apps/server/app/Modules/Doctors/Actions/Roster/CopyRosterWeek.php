<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\MemberRole;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorDisplayName;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\SeatRules;
use App\Modules\Doctors\Support\ShiftDesk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The shifts and seats of one week onto a coming week, as drafts (plan-WP-11 decision 42). Each doctor is asked again for
 * the new day; who does not fit is left out and named with the reason. A shift that already stands in the new week with the
 * same kind and hours is not made a second time, so copying twice adds nothing.
 */
final class CopyRosterWeek
{
    public function __construct(
        private readonly ShiftDesk $desk,
        private readonly SeatRules $rules,
        private readonly DoctorDisplayName $names,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string  $from  a Monday, YYYY-MM-DD, in Dhaka
     * @param  string  $to  a Monday after today
     * @return array{made: int, leftOut: list<array{doctorName: string, startsAt: string, reason: string}>}
     *
     * @throws DoctorProblem
     */
    public function handle(User $actor, string $from, string $to, string $reason): array
    {
        $reason = $this->desk->planner($actor, $reason);
        foreach (['from' => $from, 'to' => $to] as $field => $day) {
            if (DhakaTime::dayStart($day)->setTimezone(DhakaTime::ZONE)->dayOfWeekIso !== 1) {
                throw ShiftDesk::refuse('not_a_monday', 422, $field);
            }
        }
        if ($to <= DhakaTime::date($this->clock->now()) || $to === $from) {
            throw ShiftDesk::refuse('week_not_ahead', 422, 'to');
        }

        return $this->desk->write(function () use ($actor, $from, $to, $reason): array {
            // Two copies into one week, one after the other: the second then finds the shifts of the first.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["roster-week:{$to}"]);
            $source = $this->week($from);
            $standing = $this->week($to)->countBy(fn (DutyShift $shift): string => self::likeness($shift, $shift->starts_at, $shift->ends_at))->all();
            CalendarLock::takeAll(array_values($source->flatMap(fn (DutyShift $shift) => $shift->members->pluck('doctor_id'))->all()));

            $made = 0;
            $leftOut = [];
            foreach ($source as $old) {
                [$startsAt, $endsAt] = [self::moved($old->starts_at, $from, $to), self::moved($old->ends_at, $from, $to)];
                $like = self::likeness($old, $startsAt, $endsAt);
                if (($standing[$like] ?? 0) > 0) {
                    $standing[$like]--;

                    continue;
                }
                $leftOut = [...$leftOut, ...$this->copy($actor, $old, $startsAt, $endsAt, $reason)];
                $made++;
            }

            return ['made' => $made, 'leftOut' => $this->named($leftOut)];
        });
    }

    /** @return list<array{doctorId: string, startsAt: string, reason: string}> who was left out */
    private function copy(User $actor, DutyShift $old, CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $reason): array
    {
        $values = ['kind' => $old->kind, 'speciality_id' => $old->speciality_id, 'starts_at' => $startsAt, 'ends_at' => $endsAt];
        $new = DutyShift::query()->create([
            ...$values, 'rate_setting_key' => $old->rate_setting_key, 'status' => ShiftStatus::Planned->value, 'created_by' => $actor->id,
        ]);
        $leftOut = [];
        $seated = 0;
        foreach ($old->members->sortBy('doctor_id') as $member) {
            $refusal = $this->rules->refusal($member->doctor_id, MemberRole::from($member->role), $old->speciality_id, $startsAt, $endsAt, $new->id);
            if ($refusal !== null) {
                $leftOut[] = ['doctorId' => $member->doctor_id, 'startsAt' => DhakaTime::toDhaka($startsAt)->toIso8601String(), 'reason' => $refusal->reason];

                continue;
            }
            DutyShiftMember::query()->create([
                'duty_shift_id' => $new->id, 'doctor_id' => $member->doctor_id, 'role' => $member->role, 'availability' => DutyAvailability::Off->value,
            ]);
            $seated++;
        }
        $this->audit->audit('duty_shift.copied', $new, after: [...$values, 'copied_from_id' => $old->id, 'member_count' => $seated, 'left_out_count' => count($leftOut)], reason: $reason);

        return $leftOut;
    }

    /**
     * Every shift that starts in the week and was not cancelled. A doctor who was taken off a running shift is not copied.
     *
     * @return Collection<int, DutyShift>
     */
    private function week(string $monday): Collection
    {
        $first = DhakaTime::dayStart($monday);

        return DutyShift::query()->where('status', '<>', ShiftStatus::Cancelled->value)
            ->where('starts_at', '>=', $first->format('Y-m-d H:i:sP'))->where('starts_at', '<', self::moved($first, $monday, CarbonImmutable::parse($monday)->addDays(7)->toDateString())->format('Y-m-d H:i:sP'))
            ->with('members')->orderBy('starts_at')->orderBy('id')->get()
            ->each(fn (DutyShift $shift) => $shift->isLive()
                ? $shift->setRelation('members', $shift->members->whereNull('checked_out_at')->values())
                : $shift);
    }

    /** The same wall-clock time, as many days later as the weeks are apart. */
    private static function moved(CarbonImmutable $at, string $from, string $to): CarbonImmutable
    {
        $days = (int) CarbonImmutable::parse($from, 'UTC')->diffInDays(CarbonImmutable::parse($to, 'UTC'));

        return DhakaTime::fromDhaka(DhakaTime::toDhaka($at)->addDays($days)->format('Y-m-d H:i'));
    }

    private static function likeness(DutyShift $shift, CarbonImmutable $startsAt, CarbonImmutable $endsAt): string
    {
        return implode('|', [$shift->kind, $shift->speciality_id ?? '', $startsAt->getTimestamp(), $endsAt->getTimestamp()]);
    }

    /**
     * @param  list<array{doctorId: string, startsAt: string, reason: string}>  $leftOut
     * @return list<array{doctorName: string, startsAt: string, reason: string}>
     */
    private function named(array $leftOut): array
    {
        $users = DB::table('doctors')->whereIn('id', array_column($leftOut, 'doctorId'))->pluck('user_id', 'id');
        $names = $this->names->namesFor(array_values($users->all()));

        return array_map(fn (array $row): array => [
            'doctorName' => $names[$users[$row['doctorId']] ?? ''] ?? '', 'startsAt' => $row['startsAt'], 'reason' => $row['reason'],
        ], $leftOut);
    }
}
