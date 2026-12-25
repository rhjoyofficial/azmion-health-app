<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Doctors\Enums\DutyAvailability;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Models\DutyShiftMember;

/**
 * One change of a seat's duty status (plan-WP-11 decisions 43 and 44): the state machine with its history, the audit row,
 * and the event that goes out after the commit. The switch of the doctor, the port of the instant queue and the loss of the
 * right to work all come through here, so none of them can move a seat without telling it.
 *
 * Inside the caller's transaction, with the seat read under its lock.
 */
final class DutyMove
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @param  string|null  $reason  a word of the code, never what a person typed */
    public function to(DutyShiftMember $seat, DutyAvailability $to, ?string $reason = null, ?User $actor = null): void
    {
        $was = $seat->availability;
        $seat->transitionTo($to, $reason, $actor);
        $this->audit->audit('duty_status.changed', $seat, ['availability' => $was], ['availability' => $to->value], $reason);
        event(new DutyStatusChanged($seat->id, $was, $to->value));
    }
}
