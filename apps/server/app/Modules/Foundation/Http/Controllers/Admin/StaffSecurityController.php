<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Admin;

use App\Models\User;
use App\Modules\Foundation\Actions\LockAccount;
use App\Modules\Foundation\Actions\ResetSecondStep;
use App\Modules\Foundation\Actions\UnlockAccount;
use App\Modules\Foundation\Http\Requests\Admin\AdminReasonRequest;
use App\Modules\Foundation\Http\Requests\Admin\ResetSecondStepRequest;
use Illuminate\Http\RedirectResponse;

/**
 * The account buttons of AD-08 (plan-WP-09 routes table): lock, unlock and second step reset of a staff or partner
 * account call the WP-07 Actions unchanged (plan-WP-07 decisions 16 and 30: who may lock whom, never oneself, the
 * second admin for an admin's reset, the tickets spent under the account lock). The routes carry the permissions.
 */
final class StaffSecurityController
{
    public function lock(AdminReasonRequest $request, User $staffUser, LockAccount $lock): RedirectResponse
    {
        $lock->handle(StaffController::actor($request), $staffUser->id, (string) $request->validated('reason'));

        return StaffController::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.locked');
    }

    public function unlock(AdminReasonRequest $request, User $staffUser, UnlockAccount $unlock): RedirectResponse
    {
        $unlock->handle(StaffController::actor($request), $staffUser->id, (string) $request->validated('reason'));

        return StaffController::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.unlocked');
    }

    public function resetSecondStep(ResetSecondStepRequest $request, User $staffUser, ResetSecondStep $reset): RedirectResponse
    {
        $reset->handle(StaffController::actor($request), $staffUser, (string) $request->validated('reason'), StaffController::approver($request));

        return StaffController::done("/admin/staff/{$staffUser->id}", 'admin_access.toast.second_step_reset');
    }
}
