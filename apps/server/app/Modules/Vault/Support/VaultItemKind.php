<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

/** What a vault item is (vault_items_kind_check). */
enum VaultItemKind: string
{
    case Report = 'report';
    case Image = 'image';
    case Prescription = 'prescription';
    case ConsultNote = 'consult_note';
    case LabResult = 'lab_result';
    case Discharge = 'discharge';
    case Other = 'other';

    /**
     * What a person may choose for an upload; a consult note and a lab result are written by other modules
     * (plan-WP-18 decision 17).
     *
     * @return list<self>
     */
    public static function choices(): array
    {
        return [self::Report, self::Image, self::Prescription, self::Discharge, self::Other];
    }
}
