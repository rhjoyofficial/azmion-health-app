<?php

declare(strict_types=1);

use App\Core\Ledger\AccountType;
use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;

it('holds exactly the 23 codes of spec/02 section 9 and the four of plan-WP-13', function (): void {
    expect(ChartOfAccounts::codes())->toBe([
        '1000-bank', '1100-gateway-clearing', '1200-patient-dues-receivable',
        '2100-doctor-payable-pending', '2110-doctor-payable-available', '2120-doctor-payable-in-payout',
        '2200-patient-wallet', '2210-refunds-owed', '2220-patient-wallet-held', '2300-partner-payable', '2400-token-liability',
        '4100-platform-fee-revenue', '4110-consult-revenue', '4120-no-show-fee-revenue', '4130-token-breakage',
        '4140-service-commission', '5100-perk-discount-expense', '5105-coupon-promo-expense',
        '5110-gateway-fee-expense', '5120-fee-difference-expense', '5130-token-reward-expense',
        '5140-duty-hours', '5150-goodwill',
        'T1000-tokens-issued', 'T2000-user-tokens', 'T3000-tokens-redeemed', 'T3100-tokens-expired',
    ]);
});

it('puts T codes in the token book and every other code in the taka book', function (): void {
    foreach (ChartOfAccounts::codes() as $code) {
        expect(ChartOfAccounts::book($code))->toBe(str_starts_with($code, 'T') ? Book::RewardTokens : Book::MoneyBdt);
    }
});

it('types each account by its number range', function (): void {
    $expected = ['1' => AccountType::Asset, '2' => AccountType::Liability, '4' => AccountType::Revenue, '5' => AccountType::Expense];
    foreach (ChartOfAccounts::codes() as $code) {
        if (! str_starts_with($code, 'T')) {
            expect(ChartOfAccounts::type($code))->toBe($expected[$code[0]]);
        }
    }
});

it('marks the sub-ledgers of spec/02 with their owner type', function (): void {
    $owners = [];
    foreach (ChartOfAccounts::codes() as $code) {
        if (ChartOfAccounts::ownerType($code) !== null) {
            $owners[$code] = ChartOfAccounts::ownerType($code);
        }
    }

    expect($owners)->toBe([
        '1200-patient-dues-receivable' => 'user',
        '2100-doctor-payable-pending' => 'doctor',
        '2110-doctor-payable-available' => 'doctor',
        '2120-doctor-payable-in-payout' => 'doctor',
        '2200-patient-wallet' => 'user',
        '2220-patient-wallet-held' => 'user',
        '2300-partner-payable' => 'partner',
        'T2000-user-tokens' => 'user',
    ]);
});

it('keeps balances positive on the normal side of each account type', function (AccountType $type, int $debit, int $credit, int $change): void {
    expect($type->balanceChange($debit, $credit))->toBe($change);
})->with([
    'asset debit grows' => [AccountType::Asset, 400, 0, 400],
    'asset credit shrinks' => [AccountType::Asset, 0, 400, -400],
    'expense debit grows' => [AccountType::Expense, 50, 0, 50],
    'liability credit grows' => [AccountType::Liability, 0, 462, 462],
    'liability debit shrinks' => [AccountType::Liability, 231, 0, -231],
    'revenue credit grows' => [AccountType::Revenue, 0, 500, 500],
    'equity credit grows' => [AccountType::Equity, 0, 9, 9],
]);
