<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

/**
 * The permission keys WP-07 code uses (plan-WP-07 R19 skeleton). Group D maps every spec/03 section 3 row into
 * `database/data/permission-matrix.php` and the `permissions` table; every constant here must be in that catalogue
 * (PermissionCatalogueTest). Keys are dotted, `module.verb_object`. The four settings edit keys are plan-WP-05
 * decision 17 (setting_definitions.edit_permission).
 */
final class PermissionKeys
{
    public const string SETTINGS_EDIT = 'settings.edit';

    public const string SETTINGS_EDIT_CLINICAL = 'settings.edit_clinical';

    public const string SETTINGS_EDIT_MEDICAL_LEAD = 'settings.edit_medical_lead';

    public const string SETTINGS_EDIT_CONTENT = 'settings.edit_content';

    public const string USERS_LOCK = 'foundation.users.lock';

    public const string USERS_UNLOCK = 'foundation.users.unlock';

    public const string SECOND_STEP_RESET = 'foundation.second_step.reset';

    /** spec/03 M01 "Manage roles, permission sets, role assignment": the role editor and the staff pages (plan-WP-09). */
    public const string ROLES_MANAGE = 'foundation.roles.manage';

    public const string DEVICES_MANAGE_OWN = 'accounts.devices.manage_own';

    public const string SECURITY_MANAGE_OWN = 'accounts.security.manage_own';

    /** spec/03 M01 "See own menus and permissions": every login role (GET /api/v1/me/permissions, AD-03). */
    public const string MENUS_READ_OWN = 'foundation.menus.read_own';

    // plan-WP-11: the keys of the doctor pages, spec/03 M03 (and M08 for the fees).
    public const string DOCTOR_APPLICATION_SUBMIT_OWN = 'doctors.application.submit_own';

    public const string DOCTOR_APPLICATIONS_DECIDE = 'doctors.applications.decide';

    public const string DOCTORS_SUSPEND = 'doctors.doctors.suspend';

    public const string DOCTOR_CREDENTIALS_UPLOAD_OWN = 'doctors.credentials.upload_own';

    public const string DOCTOR_CREDENTIALS_APPROVE = 'doctors.credentials.approve';

    public const string DOCTOR_SCHEDULE_EDIT_OWN = 'doctors.schedule.edit_own';

    public const string DOCTOR_SCHEDULES_EDIT_ANY = 'doctors.schedules.edit_any';

    public const string DOCTOR_ROSTER_MANAGE = 'doctors.roster.manage';

    public const string DUTY_STATUS_SET_OWN = 'doctors.duty_status.set_own';

    public const string SHIFT_SWAPS_REQUEST_OWN = 'doctors.shift_swaps.request_own';

    public const string SPECIALITIES_MANAGE = 'doctors.specialities.manage';

    public const string PAYMENT_SETTINGS_CHANGE = 'payments.settings.change';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::SETTINGS_EDIT,
            self::SETTINGS_EDIT_CLINICAL,
            self::SETTINGS_EDIT_MEDICAL_LEAD,
            self::SETTINGS_EDIT_CONTENT,
            self::USERS_LOCK,
            self::USERS_UNLOCK,
            self::SECOND_STEP_RESET,
            self::ROLES_MANAGE,
            self::DEVICES_MANAGE_OWN,
            self::SECURITY_MANAGE_OWN,
            self::MENUS_READ_OWN,
            self::DOCTOR_APPLICATION_SUBMIT_OWN,
            self::DOCTOR_APPLICATIONS_DECIDE,
            self::DOCTORS_SUSPEND,
            self::DOCTOR_CREDENTIALS_UPLOAD_OWN,
            self::DOCTOR_CREDENTIALS_APPROVE,
            self::DOCTOR_SCHEDULE_EDIT_OWN,
            self::DOCTOR_SCHEDULES_EDIT_ANY,
            self::DOCTOR_ROSTER_MANAGE,
            self::DUTY_STATUS_SET_OWN,
            self::SHIFT_SWAPS_REQUEST_OWN,
            self::SPECIALITIES_MANAGE,
            self::PAYMENT_SETTINGS_CHANGE,
        ];
    }

    /** Is this ability one of the keys above? (The Gate asks PermissionSet::isCatalogueKey() for the whole catalogue.) */
    public static function has(string $ability): bool
    {
        return in_array($ability, self::all(), true);
    }
}
