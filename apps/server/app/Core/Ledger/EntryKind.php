<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * journal_entries.kind (spec/02 section 9). The database CHECK holds the same list.
 */
enum EntryKind: string
{
    case CheckoutSettled = 'checkout_settled';
    case FeeSplit = 'fee_split';
    case EarningsReleased = 'earnings_released';
    case GatewaySettlement = 'gateway_settlement';
    case Refund = 'refund';
    case WalletTopup = 'wallet_topup';
    case ServiceOrder = 'service_order';
    case FeeDifference = 'fee_difference';
    case DueSettled = 'due_settled';
    case DueWaived = 'due_waived';
    case NoShowFee = 'no_show_fee';
    case PayoutApproved = 'payout_approved';
    case PayoutPaid = 'payout_paid';
    case PayoutFailed = 'payout_failed';
    case TokenEarn = 'token_earn';
    case TokenExpire = 'token_expire';
    case InviteReward = 'invite_reward';

    // Only for finance fixing a posting mistake; refunds are never corrections (RT-02).
    case Correction = 'correction';
}
