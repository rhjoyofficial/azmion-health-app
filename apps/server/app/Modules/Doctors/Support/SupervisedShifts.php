<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Models\DutyShift;
use Illuminate\Support\Facades\DB;

/**
 * The published shifts that would be left without a supervisor if this doctor left (plan-WP-11 decision 23): the ones the
 * doctor supervises and that have not ended. One question for the page, which keeps the button off, and for the Action,
 * which asks it again under its locks.
 *
 * @phpstan-type Notice array{id: string, starts_at: string, ends_at: string}
 */
final class SupervisedShifts
{
    public function __construct(private readonly Clock $clock) {}

    /** @return list<DutyShift> soonest first */
    public function of(string $doctorId): array
    {
        return array_values(DutyShift::query()
            ->whereNotNull('published_at')->whereIn('status', ['planned', 'active'])
            ->whereRaw('ends_at > ?::timestamptz', [$this->clock->now()->format('Y-m-d H:i:s.uP')])
            ->whereExists(fn ($seat) => $seat->select(DB::raw('1'))->from('duty_shift_members')
                ->whereColumn('duty_shift_members.duty_shift_id', 'duty_shifts.id')
                ->where('duty_shift_members.doctor_id', $doctorId)->where('duty_shift_members.role', 'supervisor'))
            ->orderBy('starts_at')->orderBy('id')->get()->all());
    }

    /**
     * What the refusal carries: ids and times, no name.
     *
     * @param  list<DutyShift>  $shifts
     * @return list<Notice>
     */
    public static function facts(array $shifts): array
    {
        return array_map(fn (DutyShift $shift): array => [
            'id' => $shift->id, 'starts_at' => $shift->starts_at->toIso8601String(), 'ends_at' => $shift->ends_at->toIso8601String(),
        ], $shifts);
    }

    /** The Monday of the week in which the shift starts, Dhaka time: what the roster page opens with. */
    public static function weekOf(DutyShift $shift): string
    {
        return DhakaTime::toDhaka($shift->starts_at)->startOfWeek(1)->format('Y-m-d');
    }
}
