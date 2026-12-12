<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * The two books of the one ledger (spec/02 section 9.1). Every account and every entry belongs to one book,
 * so tokens can never be added to taka in a sum.
 */
enum Book: string
{
    // Unit: whole taka.
    case MoneyBdt = 'money_bdt';

    // Unit: whole reward tokens (CR-09, Concern C-22).
    case RewardTokens = 'reward_tokens';
}
