<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\DutyShiftMember;
use Illuminate\Support\Facades\DB;

/**
 * The only way the instant queue (WP-12) and a call (WP-16) change a seat (plan-WP-11 decision 44). Each move starts from
 * the state the queue left: `true` when it moved, `false` when the seat stood elsewhere, and then nothing is written. So
 * the end of a consult never brings back a doctor who was switched off meanwhile.
 */
final class DutyAvailabilityPort
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** The doctor is in a consult: from available only. */
    public function markBusy(string $memberId): bool
    {
        return $this->move($memberId, [DutyAvailability::Available], DutyAvailability::Busy, 'consult started');
    }

    /** The consult ended: from busy only. */
    public function markFree(string $memberId): bool
    {
        return $this->move($memberId, [DutyAvailability::Busy], DutyAvailability::Available, 'consult ended');
    }

    /** The doctor did not answer. $reason is a word of the caller's code, never what a person typed. */
    public function markAway(string $memberId, string $reason): bool
    {
        return $this->move($memberId, [DutyAvailability::Available, DutyAvailability::Busy], DutyAvailability::Away, $reason);
    }

    /** @param  list<DutyAvailability>  $from */
    private function move(string $memberId, array $from, DutyAvailability $to, string $reason): bool
    {
        return DB::transaction(function () use ($memberId, $from, $to, $reason): bool {
            // A write and not a lock alone, so that above READ COMMITTED the later of two moves fails and runs again.
            DB::update('UPDATE duty_shift_members SET updated_at = updated_at WHERE id = ?::uuid', [$memberId]);
            $member = DutyShiftMember::query()->whereKey($memberId)->first();
            if ($member === null) {
                return false;
            }
            $was = DutyAvailability::from($member->availability);
            if (! in_array($was, $from, true)) {
                return false;
            }
            $member->transitionTo($to, $reason);
            $this->audit->audit('duty_status.changed', $member, ['availability' => $was->value], ['availability' => $to->value], $reason);
            event(new DutyStatusChanged($member->id, $was->value, $to->value));

            return true;
        }, 3);
    }
}
