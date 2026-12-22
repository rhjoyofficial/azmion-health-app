<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * The admin pages that stand on a look-up of Support\StaffLookups (plan-WP-08 decisions 28 and 36). A look-up made on
 * one page never opens the other.
 */
enum StaffLookupPage: string
{
    /** AD-09, the patient account look-up (and the account history under it). */
    case Accounts = 'accounts';

    /** AD-57, the consent log. */
    case ConsentLog = 'consent_log';

    /** The audit action a search on this page is written as. */
    public function action(): string
    {
        return match ($this) {
            self::Accounts => StaffLookups::SEARCHED_ACCOUNT,
            self::ConsentLog => StaffLookups::SEARCHED_CONSENT_LOG,
        };
    }
}
