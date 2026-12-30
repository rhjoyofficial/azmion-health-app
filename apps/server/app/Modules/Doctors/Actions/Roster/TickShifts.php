<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Roster;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Enums\ShiftStatus;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Events\ShiftClosed;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\DutyShiftMember;
use App\Modules\Doctors\Support\SwapRequests;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The housekeeping of running shifts (plan-WP-11 decision 40): `active` after the start, `closed` after the end. Who is on
 * duty is asked by the clock everywhere, so a late or stopped tick blocks nobody. Running it twice changes nothing.
 *
 * Closing switches every seat off, writes when the doctor went, and copies the hourly rate as it stands now into the
 * shift: all that the pay needs. Each shift has its own transaction, so one that fails does not hold up the others.
 */
final class TickShifts
{
    public function __construct(
        private readonly SwapRequests $requests,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @return int how many shifts moved */
    public function handle(): int
    {
        $now = $this->clock->now();
        $due = DB::table('duty_shifts')->whereNotNull('published_at')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', ShiftStatus::Planned->value)->where('starts_at', '<=', self::moment($now)))
                ->orWhere(fn ($q) => $q->where('status', ShiftStatus::Active->value)->where('ends_at', '<=', self::moment($now))))
            ->orderBy('starts_at')->orderBy('id')->pluck('id');

        $moved = 0;
        foreach ($due as $shiftId) {
            try {
                $moved += DB::transaction(fn (): int => $this->tick((string) $shiftId, $now), 3);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $moved;
    }

    private function tick(string $shiftId, CarbonImmutable $now): int
    {
        // The shift row first, its requests and seats after it (lock order of decision 31).
        DB::update('UPDATE duty_shifts SET updated_at = updated_at WHERE id = ?::uuid', [$shiftId]);
        $shift = DutyShift::query()->whereKey($shiftId)->first();
        if ($shift === null || ! $shift->isLive() || $shift->starts_at > $now) {
            return 0;
        }
        $this->requests->expireStarted($shift->id);

        $was = $shift->status;
        if ($shift->ends_at > $now) {
            if ($was === ShiftStatus::Active->value) {
                return 0;
            }
            $shift->forceFill(['status' => ShiftStatus::Active->value])->save();
            $this->audit->audit('duty_shift.started', $shift, ['status' => $was], ['status' => $shift->status]);

            return 1;
        }

        $this->closeSeats($shift);
        $shift->forceFill(['status' => ShiftStatus::Closed->value, 'hourly_rate_taka' => $this->rate($shift)])->save();
        $this->audit->audit('duty_shift.closed', $shift, ['status' => $was], ['status' => $shift->status, 'hourly_rate_taka' => $shift->hourly_rate_taka]);
        event(new ShiftClosed($shift->id));

        return 1;
    }

    private function closeSeats(DutyShift $shift): void
    {
        // A write on every seat before it is read: a doctor who switches at this moment is waited for, and then seen.
        DB::update('UPDATE duty_shift_members SET updated_at = updated_at WHERE duty_shift_id = ?::uuid', [$shift->id]);
        foreach (DutyShiftMember::query()->where('duty_shift_id', $shift->id)->orderBy('id')->get() as $seat) {
            $was = $seat->availability;
            // Went off before the end: that moment counts, not the end of the shift. Who never came has no time at all.
            if ($seat->checked_in_at !== null && $seat->checked_out_at === null) {
                $seat->setAttribute('checked_out_at', $was === DutyAvailability::Off->value ? $this->lastOff($seat->id) ?? $shift->ends_at : $shift->ends_at);
            }
            if ($was === DutyAvailability::Off->value) {
                $seat->save();

                continue;
            }
            $seat->transitionTo(DutyAvailability::Off, 'shift ended');
            event(new DutyStatusChanged($seat->id, $was, DutyAvailability::Off->value));
        }
    }

    private function lastOff(string $memberId): ?CarbonImmutable
    {
        $at = DB::table('duty_status_events')->where('duty_shift_member_id', $memberId)->where('to_status', DutyAvailability::Off->value)
            ->orderByDesc('changed_at')->orderByDesc('id')->value('changed_at');

        return $at === null ? null : CarbonImmutable::parse((string) $at);
    }

    /** The three keys of ShiftKind::rateSettingKey(), written out: only a key read by name counts as used. */
    private function rate(DutyShift $shift): int
    {
        return match (ShiftKind::from($shift->kind)) {
            ShiftKind::InstantGp => $this->settings->int('shifts.rate.instant_gp_hour_taka'),
            ShiftKind::Speciality => $this->settings->int('shifts.rate.speciality_hour_taka', SettingScope::lookup(speciality: $shift->speciality_id)),
            ShiftKind::ChatReview => $this->settings->int('shifts.rate.chat_review_hour_taka'),
        };
    }

    private static function moment(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }
}
