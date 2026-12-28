<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** `invoices.kind`; each kind counts its own numbers. */
enum PaperKind: string
{
    case Receipt = 'receipt';
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';
}
