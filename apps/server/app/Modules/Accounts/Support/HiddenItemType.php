<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/**
 * What a person can hide (plan-WP-08 decision 18): the words of `privacy_rules.item_type`, and the table each kind of
 * item lives in, so a query says by itself which rules are about it.
 */
enum HiddenItemType: string
{
    case VaultItem = 'vault_item';
    case Prescription = 'prescription';
    case Consult = 'consult';
    case Observation = 'observation';

    public static function ofTable(string $table): ?self
    {
        return match ($table) {
            'vault_items' => self::VaultItem,
            'prescriptions' => self::Prescription,
            'consults' => self::Consult,
            'observations' => self::Observation,
            default => null,
        };
    }
}
