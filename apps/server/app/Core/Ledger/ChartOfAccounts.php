<?php

declare(strict_types=1);

namespace App\Core\Ledger;

/**
 * The chart of accounts of spec/02 section 9 (lead RT-01, CR-08, CR-09, C-22). New codes need a code change
 * and a review; finance cannot add them. A code with an owner type is a sub-ledger: one account per owner,
 * opened on first use by LedgerAccounts::forOwner. The others are shared accounts seeded once.
 */
final class ChartOfAccounts
{
    /**
     * Not posted while a token is worth less than one taka (C-22); kept in the chart, seeded inactive,
     * so a posting to them is refused until the accountant asks for an accrual.
     */
    public const array SEEDED_INACTIVE = ['2400-token-liability', '4130-token-breakage'];

    /**
     * code => [name, type, owner type or null].
     * Token book types (ASSUMPTION, the chart only says "token book"): issued grows with debits like an
     * expense, user tokens are owed like a liability, redeemed and expired grow with credits like revenue.
     *
     * @var array<string, array{0: string, 1: AccountType, 2: 'user'|'doctor'|'partner'|null}>
     */
    private const array CHART = [
        '1000-bank' => ['Company bank account', AccountType::Asset, null],
        '1100-gateway-clearing' => ['Gateway clearing', AccountType::Asset, null],
        '1200-patient-dues-receivable' => ['Fee differences the patient still owes', AccountType::Asset, 'user'],
        '2100-doctor-payable-pending' => ['Doctor earnings on hold', AccountType::Liability, 'doctor'],
        '2110-doctor-payable-available' => ['Doctor earnings available', AccountType::Liability, 'doctor'],
        '2120-doctor-payable-in-payout' => ['Approved withdrawals not yet paid', AccountType::Liability, 'doctor'],
        '2200-patient-wallet' => ['Patient wallet', AccountType::Liability, 'user'],
        '2210-refunds-owed' => ['Money that must go back', AccountType::Liability, null],
        '2220-patient-wallet-held' => ['Wallet money put aside for a payment under way', AccountType::Liability, 'user'],
        '2300-partner-payable' => ['Partner payable', AccountType::Liability, 'partner'],
        '2400-token-liability' => ['Value of unspent reward tokens', AccountType::Liability, null],
        '4100-platform-fee-revenue' => ['Platform fee / service charge', AccountType::Revenue, null],
        '4110-consult-revenue' => ['Consult revenue', AccountType::Revenue, null],
        '4120-no-show-fee-revenue' => ['No-show fee kept by the platform', AccountType::Revenue, null],
        '4130-token-breakage' => ['Expired tokens', AccountType::Revenue, null],
        '4140-service-commission' => ['Partner service commission', AccountType::Revenue, null],
        '5100-perk-discount-expense' => ['Perk, loyalty tier and entitlement discounts', AccountType::Expense, null],
        '5105-coupon-promo-expense' => ['Coupons and promotions', AccountType::Expense, null],
        '5110-gateway-fee-expense' => ['Gateway fees', AccountType::Expense, null],
        '5120-fee-difference-expense' => ['Fee differences waived', AccountType::Expense, null],
        '5130-token-reward-expense' => ['Value of tokens redeemed', AccountType::Expense, null],
        '5140-duty-hours' => ['Pay for duty hours', AccountType::Expense, null],
        '5150-goodwill' => ['Money given back by us alone', AccountType::Expense, null],
        'T1000-tokens-issued' => ['Tokens issued', AccountType::Expense, null],
        'T2000-user-tokens' => ['User tokens', AccountType::Liability, 'user'],
        'T3000-tokens-redeemed' => ['Tokens redeemed', AccountType::Revenue, null],
        'T3100-tokens-expired' => ['Tokens expired', AccountType::Revenue, null],
    ];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CHART);
    }

    public static function has(string $code): bool
    {
        return isset(self::CHART[$code]);
    }

    public static function book(string $code): Book
    {
        return str_starts_with($code, 'T') ? Book::RewardTokens : Book::MoneyBdt;
    }

    public static function name(string $code): string
    {
        return self::CHART[$code][0];
    }

    public static function type(string $code): AccountType
    {
        return self::CHART[$code][1];
    }

    /** @return 'user'|'doctor'|'partner'|null */
    public static function ownerType(string $code): ?string
    {
        return self::CHART[$code][2];
    }
}
