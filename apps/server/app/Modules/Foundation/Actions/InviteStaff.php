<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\NewStaffAccount;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffEnrolment;
use Illuminate\Validation\ValidationException;

/**
 * Invites a staff member (plan-WP-09 decision 36, POST /admin/staff): ADM (foundation.roles.manage), a fresh step-up
 * and a reason. The phone through BdPhone (phone_invalid; a staff account on it already: phone_in_use, 409), a work name
 * of 2 to 80 characters, an optional title and contact email, and at least one staff-kind role (role_not_staff,
 * unknown_role), never ADM nor a role that holds foundation.roles.manage (role_needs_enrolment: given only after the
 * person has set a second step, review R6).
 *
 * One transaction (NewStaffAccount, shared with the command that makes the first admin): the account (staff, active, two-step required, the language of lang.staff_default), the staff
 * profile, the second step row (PIN, on, an enrolment window of 24 hours opened by the admin, as ResetSecondStep opens
 * it), each role through GrantRole, audit rows. After commit the invite text (no code, no PIN), the same text by email
 * when an email was given (through the Notifier, R1-L1) and a notice to every admin. The invited person signs in with
 * a phone code inside the window and sets a PIN.
 */
final class InviteStaff
{
    public const int NAME_MIN = 2;

    public const int NAME_MAX = 80;

    public function __construct(
        private readonly AccessGuard $guard,
        private readonly StaffEnrolment $enrolment,
        private readonly GrantRole $grant,
        private readonly NewStaffAccount $accounts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, string>  $roles
     *
     * @throws AccessProblem|ValidationException
     */
    public function handle(User $actor, string $phone, string $displayName, ?string $title, ?string $email, array $roles, string $reason): User
    {
        $reason = $this->guard->check($actor, PermissionKeys::ROLES_MANAGE, $reason);
        $e164 = NewStaffAccount::phone($phone);
        $name = self::name($displayName);
        $title = self::title($title);
        $email = NewStaffAccount::email($email);
        $codes = array_values(array_unique($roles));
        if ($codes === []) {
            throw ValidationException::withMessages(['roles' => 'Choose at least one role.']);
        }
        $this->checkRoles($codes);

        return $this->accounts->make($actor, $e164, $name, $title, $email, ResetSecondStep::ENROL_WINDOW_HOURS, function (User $user) use ($actor, $codes, $reason): void {
            foreach ($codes as $code) {
                $this->grant->handle($user, $code, $actor);
            }
            $this->audit->audit('staff.invited', StaffAccount::subject($user->id), [], ['roles' => $codes], $reason);
            SecurityNotices::sendToAdminsAfterCommit('security.staff_invited');
        });
    }

    /** @throws ValidationException */
    public static function name(string $typed): string
    {
        $name = trim($typed);
        $length = mb_strlen($name);
        if ($length < self::NAME_MIN || $length > self::NAME_MAX) {
            throw ValidationException::withMessages(['displayName' => 'A name of 2 to 80 characters is required.']);
        }

        return $name;
    }

    /** @throws ValidationException */
    public static function title(?string $typed): ?string
    {
        $title = $typed === null ? '' : trim($typed);
        if (mb_strlen($title) > 80) {
            throw ValidationException::withMessages(['title' => 'A title of at most 80 characters.']);
        }

        return $title === '' ? null : $title;
    }

    /**
     * Every code a staff-kind role with a login that an invite may give.
     *
     * @param  list<string>  $codes
     */
    private function checkRoles(array $codes): void
    {
        $found = Role::query()->whereIn('code', $codes)->get(['id', 'code', 'account_kind', 'has_login'])->keyBy('code');
        foreach ($codes as $code) {
            $role = $found->get($code) ?? throw new AccessProblem('unknown_role', 422, 'roles');
            if ($role->account_kind !== 'staff' || ! $role->has_login) {
                throw new AccessProblem('role_not_staff', 422, 'roles');
            }
            if ($this->enrolment->roleNeedsEnrolment($role->id, $code)) {
                throw new AccessProblem('role_needs_enrolment', 422, 'roles');
            }
        }
    }
}
