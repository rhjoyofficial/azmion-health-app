<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/** The permission keys of the patient-side Accounts routes (plan-WP-08 decision 40; database/data/permission-matrix.php). */
final class AccountPermissions
{
    public const string PROFILE = 'accounts.profile.edit_own';

    public const string DEPENDANTS = 'accounts.dependants.manage';

    public const string FAMILY = 'accounts.family_adults.manage';

    public const string CAREGIVERS = 'accounts.caregivers.link';

    public const string ACTING_FOR = 'accounts.acting_for.use';

    /** "Who opened my record": the own person and the dependants of the family. */
    public const string ACCESS_LOG = 'foundation.access_log.read_own';
}
