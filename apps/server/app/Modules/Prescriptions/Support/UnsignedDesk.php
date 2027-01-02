<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Support;

use App\Core\Desk\DeskCount;
use App\Core\Desk\DeskLine;
use App\Core\Desk\DeskWork;
use App\Models\User;
use App\Modules\Calls\Support\CallPermissions;
use App\Modules\Prescriptions\Reads\UnsignedPrescriptions;

/**
 * Consults that a doctor has not finished for too long. It has no page here: the supervisor of the shift ends them in the console. The office
 * and the medical lead see that it happens, and phone.
 */
final readonly class UnsignedDesk implements DeskWork
{
    public function __construct(private DeskCount $count, private UnsignedPrescriptions $unsigned) {}

    public function linesFor(User $staff): array
    {
        return $staff->can(CallPermissions::QUALITY) || $staff->can('admin.quality_review.run')
            ? ['unsigned' => fn (): ?DeskLine => $this->count->since($this->unsigned->forOffice(), 'ended_at', null)] : [];
    }
}
