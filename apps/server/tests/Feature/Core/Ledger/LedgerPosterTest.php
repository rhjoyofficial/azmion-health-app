<?php

declare(strict_types=1);

use App\Core\Ledger\BalanceAudit;
use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerAccounts;
use App\Core\Ledger\LedgerPoster;
use App\Core\Ledger\Models\JournalEntry;
use App\Core\Ledger\Models\JournalLine as PostedLine;
use App\Core\Ledger\Models\LedgerAccount;
use App\Core\Ledger\Models\LedgerBalance;
use App\Core\Ledger\NegativeBalance;
use App\Core\Ledger\UnbalancedEntry;
use App\Core\Ledger\UnknownAccount;
use App\Core\Time\TestClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    F::seedChart();
    $this->poster = app(LedgerPoster::class);
});

function ledgerNothingWritten(): void
{
    expect(JournalEntry::query()->count())->toBe(0)
        ->and(PostedLine::query()->count())->toBe(0)
        ->and(LedgerBalance::query()->count())->toBe(0);
}

it('posts a balanced entry with its lines and updates the balances', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $wallet = F::account('2200-patient-wallet', 'patient');
    $revenue = F::account('4110-consult-revenue');
    $paymentId = (string) Str::uuid7();
    $ref = (string) Str::uuid7();

    $this->poster->post(Book::MoneyBdt, EntryKind::WalletTopup, 'payment', $paymentId, [
        JournalLine::debit($clearing, 200), JournalLine::credit($wallet, 200),
    ]);
    $this->clock->advance('2 hours');
    $entry = $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', $paymentId, [
        JournalLine::credit($revenue, 500),
        JournalLine::debit($clearing, 470),
        JournalLine::debit($wallet, 30),
    ], businessRef: $ref, memo: 'basket 1');
    F::runCommitChecksNow();

    expect($entry->book)->toBe(Book::MoneyBdt)
        ->and($entry->kind)->toBe(EntryKind::CheckoutSettled)
        ->and($entry->source_type)->toBe('payment')
        ->and($entry->source_id)->toBe($paymentId)
        ->and($entry->business_ref)->toBe($ref)
        ->and($entry->memo)->toBe('basket 1')
        ->and($entry->created_by)->toBeNull()
        ->and($entry->reverses_entry_id)->toBeNull()
        ->and($entry->occurred_at->toIso8601String())->toBe('2027-01-15T08:00:00+00:00')
        ->and($entry->seq)->toBeGreaterThan(JournalEntry::query()->where('id', '<>', $entry->id)->value('seq'))
        ->and($entry->lines()->orderBy('debit_amount')->get(['account_id', 'debit_amount', 'credit_amount'])->toArray())->toBe([
            ['account_id' => $revenue, 'debit_amount' => 0, 'credit_amount' => 500],
            ['account_id' => $wallet, 'debit_amount' => 30, 'credit_amount' => 0],
            ['account_id' => $clearing, 'debit_amount' => 470, 'credit_amount' => 0],
        ]);

    expect(F::balance($clearing))->toBe(670)
        ->and(F::balance($wallet))->toBe(170)
        ->and(F::balance($revenue))->toBe(500)
        ->and(LedgerBalance::query()->findOrFail($wallet)->last_entry_id)->toBe($entry->id)
        ->and((new BalanceAudit)->differences())->toBe([])
        ->and((new BalanceAudit)->trialBalance(Book::MoneyBdt))->toBe(0);
});

it('nets two lines on the same account', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $revenue = F::account('4110-consult-revenue');

    $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), [
        JournalLine::debit($clearing, 300), JournalLine::debit($clearing, 200), JournalLine::credit($revenue, 500),
    ]);

    expect(F::balance($clearing))->toBe(500)->and(F::balance($revenue))->toBe(500);
});

it('refuses an entry that mixes the taka and token books before writing anything', function (): void {
    expect(fn () => $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), [
        JournalLine::debit(F::account('5130-token-reward-expense'), 20),
        JournalLine::credit(F::account('T3000-tokens-redeemed'), 20),
    ]))->toThrow(UnbalancedEntry::class, 'Entry book money_bdt cannot post to account');

    ledgerNothingWritten();
});

it('refuses a token entry posted to a taka account', function (): void {
    expect(fn () => $this->poster->post(Book::RewardTokens, EntryKind::TokenEarn, 'lot', (string) Str::uuid7(), [
        JournalLine::debit(F::account('T1000-tokens-issued'), 400),
        JournalLine::credit(F::account('2200-patient-wallet', 'patient'), 400),
    ]))->toThrow(UnbalancedEntry::class, 'Entry book reward_tokens cannot post to account');

    ledgerNothingWritten();
});

it('refuses unknown, malformed and inactive accounts', function (): void {
    $revenue = F::account('4110-consult-revenue');
    $post = fn (string $other) => $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), [
        JournalLine::debit($other, 10), JournalLine::credit($revenue, 10),
    ]);

    expect(fn () => $post((string) Str::uuid7()))->toThrow(UnknownAccount::class, 'does not exist')
        ->and(fn () => $post('not-a-uuid'))->toThrow(UnknownAccount::class, 'does not exist')
        // 2400 is kept in the chart but not posted while a token is worth less than a taka (C-22).
        ->and(fn () => $post(F::account('2400-token-liability')))->toThrow(UnknownAccount::class, 'is not active');

    ledgerNothingWritten();
});

it('refuses to take an account below zero, and writes nothing', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $wallet = F::account('2200-patient-wallet', 'patient');

    $this->poster->post(Book::MoneyBdt, EntryKind::WalletTopup, 'payment', (string) Str::uuid7(), [
        JournalLine::debit($clearing, 100), JournalLine::credit($wallet, 100),
    ]);

    expect(fn () => $this->poster->post(Book::MoneyBdt, EntryKind::Refund, 'refund', (string) Str::uuid7(), [
        JournalLine::debit($wallet, 101), JournalLine::credit($clearing, 101),
    ]))->toThrow(NegativeBalance::class, 'would go to -1');

    expect(JournalEntry::query()->count())->toBe(1)
        ->and(F::balance($wallet))->toBe(100)
        ->and(F::balance($clearing))->toBe(100);
});

it('lets only gateway clearing and doctor available earnings go below zero', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $available = F::account('2110-doctor-payable-available', 'doctorA');

    $this->poster->post(Book::MoneyBdt, EntryKind::Refund, 'refund', (string) Str::uuid7(), [
        JournalLine::debit($available, 231), JournalLine::credit($clearing, 231),
    ]);

    expect(F::balance($available))->toBe(-231)->and(F::balance($clearing))->toBe(-231);
});

it('fixes a mistake with a correction entry and never edits the original', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $revenue = F::account('4110-consult-revenue');
    $original = $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), [
        JournalLine::debit($clearing, 500), JournalLine::credit($revenue, 500),
    ], businessRef: (string) Str::uuid7());

    $correction = $this->poster->reverse($original->id, memo: 'posted twice by mistake');
    F::runCommitChecksNow();

    expect($correction->kind)->toBe(EntryKind::Correction)
        ->and($correction->reverses_entry_id)->toBe($original->id)
        ->and($correction->business_ref)->toBe($original->business_ref)
        ->and($correction->lines()->where('account_id', $clearing)->value('credit_amount'))->toBe(500)
        ->and($correction->lines()->where('account_id', $revenue)->value('debit_amount'))->toBe(500)
        ->and($original->lines()->where('account_id', $clearing)->value('debit_amount'))->toBe(500)
        ->and(F::balance($clearing))->toBe(0)
        ->and(F::balance($revenue))->toBe(0);

    // The database lets an entry be reversed only once.
    expect(fn () => $this->poster->reverse($original->id))
        ->toThrow(QueryException::class, 'journal_entries_reverses_entry_id_unique');
    expect(JournalEntry::query()->count())->toBe(2)->and(F::balance($revenue))->toBe(0);
});

it('joins the caller transaction: if the caller fails, the entry is gone too', function (): void {
    $clearing = F::account('1100-gateway-clearing');
    $revenue = F::account('4110-consult-revenue');

    expect(fn () => DB::transaction(function () use ($clearing, $revenue): void {
        $this->poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'payment', (string) Str::uuid7(), [
            JournalLine::debit($clearing, 500), JournalLine::credit($revenue, 500),
        ]);

        throw new RuntimeException('payment row could not be saved');
    }))->toThrow(RuntimeException::class, 'payment row could not be saved');

    ledgerNothingWritten();
});

it('keeps balances equal to the lines after many random entries', function (): void {
    $seed = 20261212;
    mt_srand($seed);
    $codes = [
        ['1000-bank', null], ['1100-gateway-clearing', null], ['1200-patient-dues-receivable', 'patient'],
        ['2100-doctor-payable-pending', 'doctorA'], ['2110-doctor-payable-available', 'doctorA'],
        ['2110-doctor-payable-available', 'doctorB'], ['2200-patient-wallet', 'patient'], ['2200-patient-wallet', 'inviter'],
        ['2300-partner-payable', 'partner'], ['4100-platform-fee-revenue', null], ['4110-consult-revenue', null],
        ['5105-coupon-promo-expense', null], ['5110-gateway-fee-expense', null],
    ];
    $accounts = array_map(fn (array $c): string => F::account($c[0], $c[1]), $codes);
    $tokens = [F::account('T1000-tokens-issued'), F::account('T2000-user-tokens', 'patient'), F::account('T3000-tokens-redeemed')];

    $posted = 0;
    $refused = 0;
    for ($i = 0; $i < 300; $i++) {
        $book = $i % 5 === 4 ? Book::RewardTokens : Book::MoneyBdt;
        $pool = $book === Book::MoneyBdt ? $accounts : $tokens;
        $debitCount = mt_rand(1, 3);
        $creditCount = mt_rand(1, 3);
        $total = mt_rand($debitCount * $creditCount, 50_000);

        $lines = [];
        foreach ([[$debitCount, 'debit'], [$creditCount, 'credit']] as [$count, $side]) {
            // Split the total into $count positive whole parts that add up exactly.
            $left = $total;
            for ($n = $count; $n > 1; $n--) {
                $part = mt_rand(1, $left - ($n - 1));
                $lines[] = JournalLine::{$side}($pool[array_rand($pool)], $part);
                $left -= $part;
            }
            $lines[] = JournalLine::{$side}($pool[array_rand($pool)], $left);
        }
        shuffle($lines);

        try {
            $this->poster->post($book, EntryKind::CheckoutSettled, 'random', (string) Str::uuid7(), $lines);
            $posted++;
        } catch (NegativeBalance) {
            $refused++;
        }
    }
    // Random T2000 lines have no lots: only the kit's checks here (the token book is TokenBookTest).
    F::runLedgerChecksNow();

    // Recompute every balance in PHP straight from the stored lines and compare.
    $fromLines = [];
    foreach (PostedLine::query()->with('account')->get() as $line) {
        $fromLines[$line->account_id] = ($fromLines[$line->account_id] ?? 0)
            + $line->account->type->balanceChange($line->debit_amount, $line->credit_amount);
    }
    $cached = LedgerBalance::query()->pluck('balance', 'account_id')->map(fn ($b): int => (int) $b)->all();
    ksort($fromLines);
    ksort($cached);

    $negative = LedgerBalance::query()->where('balance', '<', 0)->with('account')->get()
        ->map(fn (LedgerBalance $b): string => $b->account->code)->unique()->sort()->values()->all();

    expect($posted)->toBeGreaterThan(100, "seed {$seed}: only {$posted} posted, {$refused} refused")
        ->and($posted + $refused)->toBe(300)
        ->and(JournalEntry::query()->count())->toBe($posted)
        ->and($cached)->toBe($fromLines)
        ->and((new BalanceAudit)->differences())->toBe([])
        ->and((new BalanceAudit)->trialBalance(Book::MoneyBdt))->toBe(0)
        ->and((new BalanceAudit)->trialBalance(Book::RewardTokens))->toBe(0)
        ->and(array_diff($negative, LedgerPoster::MAY_GO_NEGATIVE))->toBe([]);
});

it('opens one sub-ledger account per owner, also when asked twice', function (): void {
    $accounts = app(LedgerAccounts::class);
    $owner = (string) Str::uuid7();

    $first = $accounts->forOwner('2200-patient-wallet', 'user', $owner);
    $again = $accounts->forOwner('2200-patient-wallet', 'user', strtoupper($owner));

    expect($again)->toBe($first)
        ->and(LedgerAccount::query()->where('owner_id', $owner)->count())->toBe(1)
        ->and(fn () => $accounts->forOwner('2200-patient-wallet', 'doctor', $owner))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accounts->shared('2200-patient-wallet'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $accounts->forOwner('9999-made-up', 'user', $owner))->toThrow(InvalidArgumentException::class);
});

it('seeds the chart twice without duplicates and keeps finance switches', function (): void {
    LedgerAccount::query()->where('code', '4120-no-show-fee-revenue')->update(['is_active' => false]);

    F::seedChart();

    expect(LedgerAccount::query()->count())->toBe(19)
        ->and(LedgerAccount::query()->where('book', 'reward_tokens')->pluck('code')->sort()->values()->all())
        ->toBe(['T1000-tokens-issued', 'T3000-tokens-redeemed', 'T3100-tokens-expired'])
        ->and(LedgerAccount::query()->where('is_active', false)->pluck('code')->sort()->values()->all())
        ->toBe(['2400-token-liability', '4120-no-show-fee-revenue', '4130-token-breakage']);
});
