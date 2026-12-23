<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What a question about another person's data is for (plan-WP-08 decision 3). Ten of the thirteen are the words of
 * `access_grants.scope`; `manage` (edit the profile, family, consents and data rights: own and family_manager only),
 * `removed_record` (a removed dependant inside the restore window, decision 49) and `switched_off_record` (a dependant whose
 * deletion waits: see the request and its date, and keep the record, decision 51) are never a grant row. Each value is one
 * plain lower-case word, so a policy passes `Scope::Bookings->value` to the Core question, never a typed string.
 */
enum Scope: string
{
    case Profile = 'profile';
    case Bookings = 'bookings';
    case Consults = 'consults';
    case ConsultOnBehalf = 'consult_on_behalf';
    case Prescriptions = 'prescriptions';
    case VaultAll = 'vault_all';
    case VaultItem = 'vault_item';
    case Payments = 'payments';
    case Recordings = 'recordings';
    case ActFor = 'act_for';
    case Manage = 'manage';
    case RemovedRecord = 'removed_record';
    case SwitchedOffRecord = 'switched_off_record';
}
