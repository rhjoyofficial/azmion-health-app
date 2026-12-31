<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Booking\Support\BookingPermissions;
use App\Modules\Calls\Actions\Office\WaitsForOffice;

/** The calls that wait for a word of the office. */
final readonly class ConsultsDesk implements DeskWork
{
    public function __construct(private WaitsForOffice $waits) {}

    public function linesFor(User $staff): array
    {
        return $staff->can(BookingPermissions::NO_SHOW_OVERRIDE) ? ['consults_waiting' => fn (): ?DeskLine => $this->waits->line('/admin/consults/waiting')] : [];
    }
}
