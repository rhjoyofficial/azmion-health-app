<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * Why a viewer may touch a person's data (plan-WP-08 decision 3). Accounts' own words, not Core's AccessBasis (the
 * `access_logs.basis` values); PersonAccess::accessBasis() maps one to the other (decision 19).
 */
enum PersonBasis: string
{
    case Own = 'own';
    case FamilyManager = 'family_manager';
    case Caregiver = 'caregiver';
    case Shared = 'shared';

    /** A health worker with an open session (plan-WP-24 decision 23). Never the patient's side: only PersonGuard::authorizeHelper() gives it out. */
    case Assisted = 'assisted';
}
