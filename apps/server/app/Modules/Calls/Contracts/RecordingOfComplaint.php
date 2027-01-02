<?php

declare(strict_types=1);

namespace App\Modules\Calls\Contracts;

use App\Models\User;
use App\Modules\Calls\Enums\CaseKind;

/** The door to the recording on the page of a complaint (plan-WP-16 decision 33). The door itself asks everything again, and a reason too. */
interface RecordingOfComplaint
{
    /**
     * Null: there is no recording that can be heard, or this login does not handle the case.
     *
     * @return array{open: string, close: string, hasPicture: bool, stepUp: array<string, mixed>}|null
     */
    public function doorFor(User $staff, string $complaintId, ?string $consultId, ?string $bookingId, CaseKind $kind = CaseKind::Complaint): ?array;
}
