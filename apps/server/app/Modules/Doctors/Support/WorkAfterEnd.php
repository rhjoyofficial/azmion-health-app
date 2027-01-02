<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Modules\Doctors\Models\DutyShift;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What still stands in the plan after the last day of a doctor's registration (review of W11-B, H2 and L7): the times that
 * patients hold or have booked, and the published shifts the doctor has a seat on. Nothing of it is moved by itself; a
 * person has to give it to another doctor. It is a question and no table, so it is right each time it is asked.
 *
 * @phpstan-type HeldTime array{id: string, starts_at: CarbonImmutable, ends_at: CarbonImmutable}
 * @phpstan-type AfterEnd array{until: string|null, slots: list<HeldTime>, slotCount: int, shifts: list<DutyShift>}
 */
final class WorkAfterEnd
{
    /** How many held times are listed; the number of all of them is told beside. */
    public const int LISTED = 50;

    public function __construct(private readonly Clock $clock) {}

    /** @return AfterEnd */
    public function of(string $doctorId): array
    {
        /** @var string|null $until */
        $until = DB::table('doctors')->where('id', $doctorId)->value('credentials_valid_until');
        $now = $this->clock->now();
        $from = $until === null ? $now : max($now, DhakaTime::dayEnd($until));
        $moment = $from->format('Y-m-d H:i:s.uP');

        $held = DB::table('slots')->where('doctor_id', $doctorId)->whereIn('status', ['held', 'booked'])->whereRaw('starts_at >= ?::timestamptz', [$moment]);
        $slots = (clone $held)->orderBy('starts_at')->orderBy('id')->limit(self::LISTED)->get(['id', 'starts_at', 'ends_at'])
            ->map(fn (object $slot): array => [
                'id' => (string) $slot->id,
                'starts_at' => CarbonImmutable::parse($slot->starts_at)->utc(),
                'ends_at' => CarbonImmutable::parse($slot->ends_at)->utc(),
            ])->all();

        return [
            'until' => $until,
            'slots' => array_values($slots),
            'slotCount' => $held->count(),
            'shifts' => array_values(DutyShift::query()
                ->whereNotNull('published_at')->whereIn('status', ['planned', 'active'])->whereRaw('ends_at > ?::timestamptz', [$moment])
                ->whereExists(fn ($seat) => $seat->select(DB::raw('1'))->from('duty_shift_members')
                    ->whereColumn('duty_shift_members.duty_shift_id', 'duty_shifts.id')->where('duty_shift_members.doctor_id', $doctorId))
                ->orderBy('starts_at')->orderBy('id')->get()->all()),
        ];
    }
}
