<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Policies;

use App\Core\Auth\BasePolicy;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Auth\Access\Response;

/**
 * The doctor pages of the admin panel (AD-12, plan-WP-11 routes and decision 52): who opens a doctor, and which tabs that
 * person gets. Staff only: a supervisor holds the roster key as a doctor, so a key alone never opens a page here. An erased
 * application is not found. What a staff member may CHANGE is the key on the route plus NotSelfRule in the Action.
 *
 * A person who was not approved yet is no doctor of this page (R9, H2): only the three admin keys that have work there open
 * it (answer a fee offer, change the number, reset the PIN), and of the tabs only the fees.
 */
final class DoctorAdminPolicy extends BasePolicy
{
    /**
     * The seven keys of the menu item and of both routes, word for word (`can_any:`).
     *
     * @var list<string>
     */
    public const array OPENED_BY = [
        PermissionKeys::DOCTOR_APPLICATIONS_DECIDE,
        PermissionKeys::DOCTORS_SUSPEND,
        PermissionKeys::DOCTOR_CREDENTIALS_APPROVE,
        PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY,
        PermissionKeys::DOCTOR_ROSTER_MANAGE,
        PermissionKeys::PAYMENT_SETTINGS_CHANGE,
        PermissionKeys::ROLES_MANAGE,
    ];

    /** @var list<string> */
    public const array APPLICANT_OPENED_BY = [
        PermissionKeys::PAYMENT_SETTINGS_CHANGE,
        PermissionKeys::ROLES_MANAGE,
        PermissionKeys::SECOND_STEP_RESET,
    ];

    /** @var list<string> */
    private const array APPLICANT_TABS = ['fees'];

    /**
     * Tab => any of these keys, in the order of the page (`doctors-pages.d.ts`, DoctorTabKey).
     *
     * @var array<string, list<string>>
     */
    public const array TABS = [
        'profile' => [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE],
        'credentials' => [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTOR_CREDENTIALS_APPROVE],
        'fees' => [PermissionKeys::PAYMENT_SETTINGS_CHANGE],
        'schedule' => [PermissionKeys::DOCTOR_SCHEDULES_EDIT_ANY],
        'duty' => [PermissionKeys::ROLES_MANAGE, PermissionKeys::DOCTOR_ROSTER_MANAGE],
        'history' => [PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, PermissionKeys::DOCTORS_SUSPEND],
    ];

    public function __construct(private readonly NotSelfRule $notSelf) {}

    public function viewAny(User $user): bool
    {
        return DoctorRows::staffHolds($user, ...self::OPENED_BY);
    }

    public function view(User $user, Doctor $doctor): Response
    {
        $keys = self::wasApproved($doctor) ? self::OPENED_BY : self::APPLICANT_OPENED_BY;

        return $doctor->erased_at === null && DoctorRows::staffHolds($user, ...$keys) ? Response::allow() : $this->notFound();
    }

    /** One tab of the page; a name that is no tab is refused like a tab without its key. */
    public function viewTab(User $user, Doctor $doctor, string $tab): Response
    {
        return $this->opensTab($user, $doctor, $tab) ? Response::allow() : $this->notFound();
    }

    /** @return list<string> the tabs this person gets on this doctor, in the order of the page */
    public function tabsFor(User $user, Doctor $doctor): array
    {
        return array_values(array_filter(array_keys(self::TABS), fn (string $tab): bool => $this->opensTab($user, $doctor, $tab)));
    }

    private function opensTab(User $user, Doctor $doctor, string $tab): bool
    {
        $keys = self::TABS[$tab] ?? [];
        if ($keys === [] || $doctor->erased_at !== null || ! DoctorRows::staffHolds($user, ...$keys)) {
            return false;
        }
        if (! self::wasApproved($doctor)) {
            return in_array($tab, self::APPLICANT_TABS, true);
        }

        // Nobody reads who reviewed them and what was noted (M1).
        return $tab !== 'history' || ! $this->notSelf->isSelf($user, $doctor->id);
    }

    private static function wasApproved(Doctor $doctor): bool
    {
        return in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value, DoctorStatus::Left->value], true);
    }
}
