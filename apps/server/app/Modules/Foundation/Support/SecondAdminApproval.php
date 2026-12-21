<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Models\User;

/**
 * The second admin's consent to one pending staff_approvals row (WP-09 security review 19 Dec, departure FIX-1).
 * Made only by DecideStaffApproval for the signed-in admin who approves, and handed to the guarded Action
 * (ChangeStaffPhone, ResetSecondStep), which spends the pending row in its own transaction under the account lock
 * (StaffApprovals::spend). A phone change spends its row first and then hands the same consent to ResetSecondStep,
 * which accepts it only once spent in this run (`spent`).
 */
final class SecondAdminApproval
{
    private bool $spent = false;

    public function __construct(
        public readonly string $approvalId,
        public readonly User $approver,
        public readonly string $action,
    ) {}

    public function markSpent(): void
    {
        $this->spent = true;
    }

    public function isSpent(): bool
    {
        return $this->spent;
    }
}
