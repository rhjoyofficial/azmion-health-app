<?php

declare(strict_types=1);

namespace App\Core\People\Contracts;

/**
 * Is this person switched off: a deletion of their record was accepted and they may still come back (CR-28, plan-WP-08
 * decision 51)? Then nobody opens the record, nothing new starts for them and nothing is sent about them. The Accounts
 * module answers; every module that books, reminds, offers or shares asks it before it acts for a person. For a list use
 * the SQL of `App\Modules\Accounts\Support\SwitchedOff` through an Action or event of that module, never a query of its tables.
 */
interface SwitchedOffPeople
{
    /** False for an id that is no person: the caller finds nobody anyway. */
    public function isOff(string $personId): bool;
}
