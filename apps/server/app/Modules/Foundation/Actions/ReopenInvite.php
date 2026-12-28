<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecondStepLock;
use App\Modules\Foundation\Support\StaffApprovals;
use App\Modules\Foundation\Support\StaffEnrolment;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Support\Facades\DB;

/**
 * Opens an invite again (plan-WP-09 decision 36, POST /admin/staff/{user}/reopen-invite): an account that never set
 * its second step gets a new 24 hour window, opened by the admin, and the invite text again. ADM, a fresh step-up, a
 * reason. Refused (not_an_open_invite, 409) for an account that is not active, one that is enrolled, and one that
 * holds or EVER held ADM (StaffApprovals::needsSecondAdmin, the one place for target checks; plan-WP-09 decision 54
 * with the owner's decision A): such an account's window opens only through a second step reset, which asks a second
 * admin to approve. Taking ADM away first is no way around it: before, only an account holding ADM now was refused,
 * so one admin removed ADM alone and then reopened a lapsed window alone (verifier round 3, R3-L2).
 */
final class ReopenInvite
{
    public function __construct(
        private readonly AccessGuard $guard,
        private readonly StaffEnrolment $enrolment,
        private readonly StaffApprovals $approvals,
        private readonly SecondStepLock $lock,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws AccessProblem */
    public function handle(User $actor, User $target, string $reason): void
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $this->guard->staffTarget($target);

        DB::transaction(function () use ($actor, $target, $reason): void {
            $this->lock->lockUser($target->id);
            $account = User::query()->findOrFail($target->id);
            if ($account->status !== 'active' || $this->enrolment->isEnrolled($account->id)
                || $this->approvals->needsSecondAdmin($account->id)) {
                throw new AccessProblem('not_an_open_invite', 409, 'form');
            }
            $until = $this->clock->now()->addHours(ResetSecondStep::ENROL_WINDOW_HOURS);
            $updated = DB::table('user_two_factor')->where('user_id', $account->id)->update([
                'enabled' => true, 'enrol_until' => $until->format('Y-m-d H:i:s.uP'), 'enrol_opened_by' => $actor->id,
                'updated_at' => $this->clock->now()->format('Y-m-d H:i:s.uP'),
            ]);
            if ($updated === 0) {
                throw new AccessProblem('not_an_open_invite', 409, 'form');
            }
            $this->audit->audit('staff.invite_reopened', StaffAccount::subject($account->id), [], ['enrol_until' => $until->toIso8601String()], $reason);

            $phone = $account->phone_enc;
            if (is_string($phone) && $phone !== '') {
                StaffTexts::sendAfterCommit($account, $phone, StaffTexts::INVITE, [
                    'hours' => ResetSecondStep::ENROL_WINDOW_HOURS, 'link' => StaffTexts::signInLink(),
                ]);
            }
        }, 2);
    }
}
