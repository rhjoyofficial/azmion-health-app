<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** money_differences.kind (plan-WP-13 decision 41) */
enum DifferenceKind: string
{
    case BankOnly = 'bank_only';
    case OursOnly = 'ours_only';
    case Amount = 'amount';
    case Twice = 'twice';
    case RefundUnknown = 'refund_unknown';
    case UnusedWaits = 'unused_waits';
    case RefundAmount = 'refund_amount';
    case Ledger = 'ledger';
    /** The lines of a paper do not add up. */
    case Paper = 'paper';
}
