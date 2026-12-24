<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/**
 * What a timeline row points at: the words of `timeline_entries.ref_type`. The database has no list for it; the Vault
 * module owns the set (plan-WP-18 decision 23), so a module that writes a new kind of row adds its word here.
 */
enum TimelineRef: string
{
    case VaultItem = 'vault_item';
    case Consult = 'consult';
    case Prescription = 'prescription';
    case ServiceOrder = 'service_order';
    case Observation = 'observation';
}
