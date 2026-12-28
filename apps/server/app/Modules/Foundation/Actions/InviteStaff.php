<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Actions;

use App\Core\Audit\AuditLogger;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Models\Role;
use App\Modules\Foundation\Models\StaffAccount;
use App\Modules\Foundation\Models\StaffProfile;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\Support\AccessGuard;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecurityNotices;
use App\Modules\Foundation\Support\StaffEnrolment;
use App\Modules\Foundation\Support\StaffTexts;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invites a staff member (plan-WP-09 decision 36, POST /admin/staff): ADM (foundation.roles.manage), a fresh step-up
 * and a reason. The phone through BdPhone (phone_invalid; a staff account on it already: phone_in_use, 409), a work name
 * of 2 to 80 characters, an optional title and contact email, and at least one staff-kind role (role_not_staff,
 * unknown_role), never ADM nor a role that holds foundation.roles.manage (role_needs_enrolment: given only after the
 * person has set a second step, review R6).
 *
 * One transaction: the account (staff, active, two-step required, the language of lang.staff_default), the staff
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
        private readonly Clock $clock,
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
        $e164 = BdPhone::tryParse($phone) ?? throw new AccessProblem('phone_invalid', 422, 'phone');
        $name = self::name($displayName);
        $title = self::title($title);
        $email = $email === null || trim($email) === '' ? null : strtolower(trim($email));
        $codes = array_values(array_unique($roles));
        if ($codes === []) {
            throw ValidationException::withMessages(['roles' => 'Choose at least one role.']);
        }
        $this->checkRoles($codes);
        $hash = BlindIndex::of(BlindIndex::PHONE, $e164);
        if ($this->phoneInUse($hash)) {
            throw new AccessProblem('phone_in_use', 409, 'phone');
        }

        try {
            $user = DB::transaction(function () use ($actor, $e164, $hash, $name, $title, $email, $codes, $reason): User {
                $now = $this->clock->now();
                $locale = StaffTexts::staffLocale();
                $user = new User;
                $user->forceFill([
                    'account_kind' => 'staff', 'status' => 'active', 'phone_enc' => $e164, 'phone_hash' => $hash,
                    'email' => $email, 'locale' => $locale, 'two_factor_required' => true,
                ])->save();
                StaffProfile::query()->create([
                    'user_id' => $user->id, 'display_name' => $name, 'title' => $title,
                    'created_by' => $actor->id, 'updated_by' => $actor->id,
                ]);
                UserTwoFactor::query()->create([
                    'user_id' => $user->id, 'method' => 'pin', 'enabled' => true,
                    'enrol_until' => $now->addHours(ResetSecondStep::ENROL_WINDOW_HOURS), 'enrol_opened_by' => $actor->id,
                ]);
                foreach ($codes as $code) {
                    $this->grant->handle($user, $code, $actor);
                }
                $this->audit->audit('staff.invited', StaffAccount::subject($user->id), [], ['roles' => $codes], $reason);

                $values = ['hours' => ResetSecondStep::ENROL_WINDOW_HOURS, 'link' => StaffTexts::signInLink()];
                StaffTexts::sendAfterCommit($user, $e164, StaffTexts::INVITE, $values);
                if ($email !== null) {
                    // Decision 36: the same text through the Notifier's mail log (verifier round 1, R1-L1).
                    StaffTexts::mailAfterCommit($user, StaffTexts::INVITE, $values);
                }
                SecurityNotices::sendToAdminsAfterCommit('security.staff_invited');

                return $user;
            }, 2);
        } catch (QueryException $e) {
            // The same number invited twice at once: the unique index decides.
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'users_phone_hash_kind_unique')) {
                throw new AccessProblem('phone_in_use', 409, 'phone');
            }
            throw $e;
        }

        return $user->refresh();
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

    private function phoneInUse(string $hash): bool
    {
        return DB::table('users')->where('account_kind', 'staff')->where('phone_hash', Bytea::literal($hash))->exists();
    }
}
