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

    public const string DEVICES_MANAGE_OWN = 'accounts.devices.manage_own';

    public const string SECURITY_MANAGE_OWN = 'accounts.security.manage_own';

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
            self::DEVICES_MANAGE_OWN,
            self::SECURITY_MANAGE_OWN,
        ];
    }

    /** Is this ability a catalogue permission (answered by the permission set), not a policy ability? */
    public static function has(string $ability): bool
    {
        return in_array($ability, self::all(), true);
    }
}
