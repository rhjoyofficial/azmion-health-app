<?php

declare(strict_types=1);

use App\Core\Ledger\BalanceAudit;
use App\Core\Ledger\Book;
use App\Core\Ledger\ChartOfAccounts;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\Models\JournalEntry;
use App\Core\Time\TestClock;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

/*
 * RT-01: every posting row of spec/02 section 9 is a test case. Each row is posted on its own, after a
 * funding entry that gives every account the row draws down enough balance (no account but 1100 and
 * 2110 may go below zero). Then the deferred database balance check is run, and the balances must
 * move by exactly the row's amounts.
 *
 * Line format: [code, owner key or null, amount].
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    F::seedChart();
});

dataset('posting rows', [
    'row 1 checkout settled' => [Book::MoneyBdt, EntryKind::CheckoutSettled,
        [['1100-gateway-clearing', null, 400], ['2200-patient-wallet', 'patient', 30], ['5105-coupon-promo-expense', null, 50], ['5130-token-reward-expense', null, 20]],
        [['4110-consult-revenue', null, 500]], 500],
    'row 1t token redemption' => [Book::RewardTokens, EntryKind::CheckoutSettled,
        [['T2000-user-tokens', 'patient', 2400]], [['T3000-tokens-redeemed', null, 2400]], 2400],
    'row 2 fee split, platform bears discount' => [Book::MoneyBdt, EntryKind::FeeSplit,
        [['4110-consult-revenue', null, 462]], [['2100-doctor-payable-pending', 'doctorA', 462]], 462],
    'row 2s fee split, shared discount' => [Book::MoneyBdt, EntryKind::FeeSplit,
        [['4110-consult-revenue', null, 398]], [['2100-doctor-payable-pending', 'doctorA', 398]], 398],
    'row 3 pass_through settled' => [Book::MoneyBdt, EntryKind::CheckoutSettled,
        [['1100-gateway-clearing', null, 438], ['2200-patient-wallet', 'patient', 30], ['5105-coupon-promo-expense', null, 50], ['5130-token-reward-expense', null, 20]],
        [['2100-doctor-payable-pending', 'doctorA', 500], ['4100-platform-fee-revenue', null, 38]], 538],
    'row 4 earnings released' => [Book::MoneyBdt, EntryKind::EarningsReleased,
        [['2100-doctor-payable-pending', 'doctorA', 462]], [['2110-doctor-payable-available', 'doctorA', 462]], 462],
    'row 5 gateway settlement' => [Book::MoneyBdt, EntryKind::GatewaySettlement,
        [['1000-bank', null, 391], ['5110-gateway-fee-expense', null, 9]], [['1100-gateway-clearing', null, 400]], 400],
    'row 6 full refund, earning pending' => [Book::MoneyBdt, EntryKind::Refund,
        [['2100-doctor-payable-pending', 'doctorA', 462], ['4110-consult-revenue', null, 38]],
        [['1100-gateway-clearing', null, 400], ['2200-patient-wallet', 'patient', 30], ['5105-coupon-promo-expense', null, 50], ['5130-token-reward-expense', null, 20]], 500],
    'row 6t tokens re-issued' => [Book::RewardTokens, EntryKind::Refund,
        [['T1000-tokens-issued', null, 2400]], [['T2000-user-tokens', 'patient', 2400]], 2400],
    'row 7 partial refund, earning available' => [Book::MoneyBdt, EntryKind::Refund,
        [['2110-doctor-payable-available', 'doctorA', 231], ['4110-consult-revenue', null, 19]],
        [['1100-gateway-clearing', null, 215], ['5105-coupon-promo-expense', null, 25], ['5130-token-reward-expense', null, 10]], 250],
    'row 7t tokens re-issued' => [Book::RewardTokens, EntryKind::Refund,
        [['T1000-tokens-issued', null, 1200]], [['T2000-user-tokens', 'patient', 1200]], 1200],
    'row 8 partial refund after payout' => [Book::MoneyBdt, EntryKind::Refund,
        [['2110-doctor-payable-available', 'doctorA', 231], ['4110-consult-revenue', null, 19]],
        [['1100-gateway-clearing', null, 215], ['5105-coupon-promo-expense', null, 25], ['5130-token-reward-expense', null, 10]], 250],
    'row 9 late payment refunded' => [Book::MoneyBdt, EntryKind::Refund,
        [['4110-consult-revenue', null, 500]],
        [['1100-gateway-clearing', null, 400], ['2200-patient-wallet', 'patient', 30], ['5105-coupon-promo-expense', null, 50], ['5130-token-reward-expense', null, 20]], 500],
    'row 10 withdrawal approved' => [Book::MoneyBdt, EntryKind::PayoutApproved,
        [['2110-doctor-payable-available', 'doctorA', 3000]], [['2120-doctor-payable-in-payout', 'doctorA', 3000]], 3000],
    'row 11 withdrawal paid' => [Book::MoneyBdt, EntryKind::PayoutPaid,
        [['2120-doctor-payable-in-payout', 'doctorA', 3000]], [['1000-bank', null, 3000]], 3000],
    'row 12 payout failed' => [Book::MoneyBdt, EntryKind::PayoutFailed,
        [['2120-doctor-payable-in-payout', 'doctorA', 3000]], [['2110-doctor-payable-available', 'doctorA', 3000]], 3000],
    'row 13t tokens earned' => [Book::RewardTokens, EntryKind::TokenEarn,
        [['T1000-tokens-issued', null, 400]], [['T2000-user-tokens', 'patient', 400]], 400],
    'row 14t tokens expired' => [Book::RewardTokens, EntryKind::TokenExpire,
        [['T2000-user-tokens', 'patient', 600]], [['T3100-tokens-expired', null, 600]], 600],
    'row 15 invite reward' => [Book::RewardTokens, EntryKind::InviteReward,
        [['T1000-tokens-issued', null, 6000]], [['T2000-user-tokens', 'inviter', 6000]], 6000],
    'row 16 wallet top-up' => [Book::MoneyBdt, EntryKind::WalletTopup,
        [['1100-gateway-clearing', null, 200]], [['2200-patient-wallet', 'patient', 200]], 200],
    'row 17 partner service order' => [Book::MoneyBdt, EntryKind::ServiceOrder,
        [['1100-gateway-clearing', null, 1000]], [['2300-partner-payable', 'partner', 900], ['4140-service-commission', null, 100]], 1000],
    'row 18a pass to a dearer doctor, paid' => [Book::MoneyBdt, EntryKind::FeeDifference,
        [['2100-doctor-payable-pending', 'doctorA', 462], ['2200-patient-wallet', 'patient', 40], ['1100-gateway-clearing', null, 60]],
        [['2100-doctor-payable-pending', 'doctorB', 555], ['4110-consult-revenue', null, 7]], 562],
    'row 18b pass to a dearer doctor, kept as a due' => [Book::MoneyBdt, EntryKind::FeeDifference,
        [['2100-doctor-payable-pending', 'doctorA', 462], ['1200-patient-dues-receivable', 'patient', 100]],
        [['2100-doctor-payable-pending', 'doctorB', 555], ['4110-consult-revenue', null, 7]], 562],
    'row 18c due paid' => [Book::MoneyBdt, EntryKind::DueSettled,
        [['1100-gateway-clearing', null, 100]], [['1200-patient-dues-receivable', 'patient', 100]], 100],
    'row 18d due waived' => [Book::MoneyBdt, EntryKind::DueWaived,
        [['5120-fee-difference-expense', null, 100]], [['1200-patient-dues-receivable', 'patient', 100]], 100],
    'row 18e pass to a cheaper doctor' => [Book::MoneyBdt, EntryKind::FeeDifference,
        [['2100-doctor-payable-pending', 'doctorA', 462], ['4110-consult-revenue', null, 8]],
        [['2100-doctor-payable-pending', 'doctorC', 370], ['2200-patient-wallet', 'patient', 100]], 470],
]);

/**
 * @param  list<array{0: string, 1: string|null, 2: int}>  $debits
 * @param  list<array{0: string, 1: string|null, 2: int}>  $credits
 * @return array{lines: list<JournalLine>, change: array<string, int>, codes: array<string, string>}
 */
function ledgerRowLines(array $debits, array $credits): array
{
    $lines = [];
    $change = [];
    $codes = [];
    foreach ([[$debits, true], [$credits, false]] as [$side, $isDebit]) {
        foreach ($side as [$code, $owner, $amount]) {
            $id = F::account($code, $owner);
            $lines[] = $isDebit ? JournalLine::debit($id, $amount) : JournalLine::credit($id, $amount);
            $change[$id] = ($change[$id] ?? 0) + ChartOfAccounts::type($code)->balanceChange($isDebit ? $amount : 0, $isDebit ? 0 : $amount);
            $codes[$id] = $code;
        }
    }

    return ['lines' => $lines, 'change' => $change, 'codes' => $codes];
}

/** Gives an account enough balance for the row, against 1100 (taka) or T1000 / T3000 (tokens). */
function ledgerFundAccount(Book $book, string $accountId, string $code, int $amount): void
{
    $other = $book === Book::MoneyBdt
        ? F::account('1100-gateway-clearing')
        : F::account(ChartOfAccounts::type($code)->growsWithDebit() ? 'T3000-tokens-redeemed' : 'T1000-tokens-issued');

    $lines = ChartOfAccounts::type($code)->growsWithDebit()
        ? [JournalLine::debit($accountId, $amount), JournalLine::credit($other, $amount)]
        : [JournalLine::debit($other, $amount), JournalLine::credit($accountId, $amount)];

    app(LedgerPoster::class)->post($book, EntryKind::CheckoutSettled, 'test_funding', (string) Str::uuid7(), $lines);
}

it('posts every spec/02 posting row balanced and accepted by the database', function (
    Book $book, EntryKind $kind, array $debits, array $credits, int $total,
): void {
    expect(array_sum(array_column($debits, 2)))->toBe($total)
        ->and(array_sum(array_column($credits, 2)))->toBe($total);

    ['lines' => $lines, 'change' => $change, 'codes' => $codes] = ledgerRowLines($debits, $credits);

    foreach ($change as $id => $delta) {
        if ($delta < 0 && ! in_array($codes[$id], LedgerPoster::MAY_GO_NEGATIVE, true)) {
            ledgerFundAccount($book, $id, $codes[$id], -$delta);
        }
    }
    $before = array_map(fn (string $id): int => F::balance($id), array_combine(array_keys($change), array_keys($change)));

    $entry = app(LedgerPoster::class)->post($book, $kind, 'checkout', (string) Str::uuid7(), $lines, businessRef: (string) Str::uuid7());
    // The token rows post T2000 lines with no lot: only the kit's checks here (the token book is TokenBookTest).
    F::runLedgerChecksNow();

    $stored = JournalEntry::query()->with('lines')->findOrFail($entry->id);
    expect($stored->book)->toBe($book)
        ->and($stored->kind)->toBe($kind)
        ->and($stored->lines)->toHaveCount(count($lines))
        ->and((int) $stored->lines->sum('debit_amount'))->toBe($total)
        ->and((int) $stored->lines->sum('credit_amount'))->toBe($total);

    foreach ($change as $id => $delta) {
        expect(F::balance($id))->toBe($before[$id] + $delta, "balance of {$codes[$id]}");
    }

    $audit = new BalanceAudit;
    expect($audit->differences())->toBe([])
        ->and($audit->trialBalance(Book::MoneyBdt))->toBe(0)
        ->and($audit->trialBalance(Book::RewardTokens))->toBe(0);
})->with('posting rows');

it('lets the doctor available balance go negative after a clawback (rows 7 and 8: owed back)', function (): void {
    $available = F::account('2110-doctor-payable-available', 'doctorA');
    ['lines' => $lines] = ledgerRowLines(
        [['2110-doctor-payable-available', 'doctorA', 231], ['4110-consult-revenue', null, 19]],
        [['1100-gateway-clearing', null, 215], ['5105-coupon-promo-expense', null, 25], ['5130-token-reward-expense', null, 10]],
    );
    ledgerFundAccount(Book::MoneyBdt, F::account('4110-consult-revenue'), '4110-consult-revenue', 19);
    ledgerFundAccount(Book::MoneyBdt, F::account('5105-coupon-promo-expense'), '5105-coupon-promo-expense', 25);
    ledgerFundAccount(Book::MoneyBdt, F::account('5130-token-reward-expense'), '5130-token-reward-expense', 10);

    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::Refund, 'refund', (string) Str::uuid7(), $lines);
    F::runCommitChecksNow();

    expect(F::balance($available))->toBe(-231);
});
