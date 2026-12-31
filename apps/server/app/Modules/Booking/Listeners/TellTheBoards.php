<?php

declare(strict_types=1);

namespace App\Modules\Booking\Listeners;

use App\Modules\Booking\Enums\QueueStatus;
use App\Modules\Booking\Events\BoardMoved;
use App\Modules\Booking\Events\OfferChanged;
use App\Modules\Booking\Events\QueueMoved;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Events\DutyStatusChanged;
use App\Modules\Doctors\Support\DutySeats;

/** The line or a doctor of the shift changed: every board of a running shift hears it. A board that hears nothing asks every ten seconds. */
final class TellTheBoards
{
    public function __construct(private readonly DutySeats $seats) {}

    public function handle(QueueMoved|OfferChanged|DutyStatusChanged $news): void
    {
        // What has changed is done already: no broken line takes it back.
        rescue(function (): void {
            $shifts = $this->seats->runningShifts(ShiftKind::InstantGp);
            if ($shifts === []) {
                return;
            }
            $waiting = QueueEntry::query()->whereIn('status', QueueStatus::IN_LINE)->count();
            $there = $this->seats->presentByShift(ShiftKind::InstantGp);
            foreach ($shifts as $shiftId) {
                event(new BoardMoved($shiftId, $waiting, count($there[$shiftId] ?? [])));
            }
        });
    }
}
