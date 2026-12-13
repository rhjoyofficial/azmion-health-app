<?php

declare(strict_types=1);

use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use App\Core\Time\TestClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

/*
 * The database refuses a wrong ledger write by itself, even from code that bypasses LedgerPoster (RT-01).
 */

/**
 * Raw SQL on a separate connection that really COMMITS (outside the test transaction). Opens two sub-ledger
 * accounts of a fresh owner, so it never waits on rows of the test transaction, then runs $write.
 * Returns the error raised at COMMIT, or null when the commit went through.
 *
 * @param  Closure(PDO, array{wallet: string, dues: string, tokens: string}): void  $write
 */
function ledgerCommitRaw(Closure $write): ?string
{
    $pdo = F::separateConnection('ledger_raw')->getPdo();
    $owner = (string) Str::uuid7();
    $accounts = [];
    $error = null;

    $pdo->beginTransaction();
    try {
        foreach (['wallet' => ['money_bdt', '2200-patient-wallet', 'liability'], 'dues' => ['money_bdt', '1200-patient-dues-receivable', 'asset'], 'tokens' => ['reward_tokens', 'T2000-user-tokens', 'liability']] as $key => [$book, $code, $type]) {
            $statement = $pdo->prepare("INSERT INTO ledger_accounts (book, code, name, type, owner_type, owner_id) VALUES (?, ?, 'raw test', ?, 'user', ?) RETURNING id");
            $statement->execute([$book, $code, $type, $owner]);
            $accounts[$key] = (string) $statement->fetchColumn();
        }
        /** @var array{wallet: string, dues: string, tokens: string} $accounts */
        $write($pdo, $accounts);
        $pdo->commit();
    } catch (PDOException $e) {
        $error = $e->getMessage();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }

    // Nothing of a refused transaction may stay behind.
    $left = $pdo->prepare('SELECT count(*) FROM ledger_accounts WHERE owner_id = ?');
    $left->execute([$owner]);
    $remaining = (int) $left->fetchColumn();
    if ($error === null) {
        // A committed entry can never be deleted (append-only), so the committed rows go by TRUNCATE, which the
        // ledger refuses too: replica role skips ordinary triggers for this session only (test cleanup, superuser).
        // Safe here: the test transaction has not touched the ledger tables, and nothing else commits to them.
        $pdo->exec('SET session_replication_role = replica');
        $pdo->exec('TRUNCATE ledger_balances, journal_lines, journal_entries, ledger_accounts CASCADE');
        $pdo->exec('SET session_replication_role = DEFAULT');
    }
    DB::purge('ledger_raw');
    expect($remaining)->toBe($error === null ? 3 : 0);

    return $error;
}

function ledgerRawEntry(PDO $pdo, string $book = 'money_bdt'): string
{
    $statement = $pdo->prepare("INSERT INTO journal_entries (book, kind, source_type, source_id, occurred_at) VALUES (?, 'checkout_settled', 'raw', uuidv7(), now()) RETURNING id");
    $statement->execute([$book]);

    return (string) $statement->fetchColumn();
}

function ledgerRawLine(PDO $pdo, string $entry, string $account, int $debit, int $credit): void
{
    $pdo->prepare('INSERT INTO journal_lines (entry_id, account_id, debit_amount, credit_amount) VALUES (?, ?, ?, ?)')
        ->execute([$entry, $account, $debit, $credit]);
}

it('refuses at COMMIT an unbalanced entry written with raw SQL', function (): void {
    $error = ledgerCommitRaw(function (PDO $pdo, array $a): void {
        $entry = ledgerRawEntry($pdo);
        ledgerRawLine($pdo, $entry, $a['dues'], 500, 0);
        ledgerRawLine($pdo, $entry, $a['wallet'], 0, 499);
        // Each INSERT above succeeded: the check waits for COMMIT.
    });

    fwrite(STDERR, PHP_EOL.'[ledger] raw unbalanced entry, COMMIT refused with: '.$error.PHP_EOL);
    expect($error)->toContain('SQLSTATE[23514]')->toContain('is unbalanced: debit 500 <> credit 499');
});

it('refuses at COMMIT an entry with one line or with no lines', function (): void {
    $oneLine = ledgerCommitRaw(function (PDO $pdo, array $a): void {
        ledgerRawLine($pdo, ledgerRawEntry($pdo), $a['dues'], 500, 0);
    });
    $noLines = ledgerCommitRaw(function (PDO $pdo): void {
        ledgerRawEntry($pdo);
    });

    expect($oneLine)->toContain('has 1 line(s), at least 2 needed')
        ->and($noLines)->toContain('has 0 line(s), at least 2 needed');
});

it('refuses at COMMIT an entry whose lines are in another book', function (): void {
    $error = ledgerCommitRaw(function (PDO $pdo, array $a): void {
        $entry = ledgerRawEntry($pdo);
        ledgerRawLine($pdo, $entry, $a['dues'], 120, 0);
        ledgerRawLine($pdo, $entry, $a['tokens'], 0, 120);
    });

    expect($error)->toContain('on an account of another book');
});

it('commits a balanced raw entry (control: the check is not refusing everything)', function (): void {
    $error = ledgerCommitRaw(function (PDO $pdo, array $a): void {
        $entry = ledgerRawEntry($pdo);
        ledgerRawLine($pdo, $entry, $a['dues'], 300, 0);
        ledgerRawLine($pdo, $entry, $a['wallet'], 0, 300);
    });

    expect($error)->toBeNull();
});

it('checks each line shape at once: one side only, never negative', function (int $debit, int $credit, string $constraint): void {
    TestClock::install();
    F::seedChart();
    $entry = app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::WalletTopup, 'payment', (string) Str::uuid7(), [
        JournalLine::debit(F::account('1100-gateway-clearing'), 10), JournalLine::credit(F::account('2200-patient-wallet', 'patient'), 10),
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('journal_lines')->insert([
        'entry_id' => $entry->id, 'account_id' => F::account('1000-bank'), 'debit_amount' => $debit, 'credit_amount' => $credit,
    ])))->toThrow(QueryException::class, $constraint);
})->with([
    'both sides' => [5, 5, 'journal_lines_one_side'],
    'neither side' => [0, 0, 'journal_lines_one_side'],
    'negative debit' => [-5, 0, 'journal_lines_debit_amount_check'],
    'negative credit' => [0, -5, 'journal_lines_credit_amount_check'],
]);

it('refuses UPDATE and DELETE on posted entries and lines (append-only)', function (string $sql): void {
    TestClock::install();
    F::seedChart();
    $entry = app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::WalletTopup, 'payment', (string) Str::uuid7(), [
        JournalLine::debit(F::account('1100-gateway-clearing'), 10), JournalLine::credit(F::account('2200-patient-wallet', 'patient'), 10),
    ]);

    expect(fn () => DB::transaction(fn () => DB::statement($sql, [$entry->id])))
        ->toThrow(QueryException::class, 'refused');
    expect(DB::table('journal_lines')->where('entry_id', $entry->id)->sum('debit_amount'))->toEqual(10);
})->with([
    'update entry' => ["UPDATE journal_entries SET memo = 'changed' WHERE id = ?"],
    'delete entry' => ['DELETE FROM journal_entries WHERE id = ?'],
    'update line amount' => ['UPDATE journal_lines SET debit_amount = 9999 WHERE entry_id = ? AND debit_amount > 0'],
    'delete lines' => ['DELETE FROM journal_lines WHERE entry_id = ?'],
]);

it('refuses TRUNCATE of the posted ledger', function (string $table): void {
    // TRUNCATE skips row triggers, so each table carries a statement trigger of its own.
    expect(fn () => DB::transaction(fn () => DB::statement("TRUNCATE {$table} CASCADE")))
        ->toThrow(QueryException::class, "append-only table {$table}: TRUNCATE refused");
})->with(['journal_entries', 'journal_lines', 'ledger_balances']);

it('refuses a reversal link on anything but a correction', function (): void {
    TestClock::install();
    F::seedChart();
    $entry = app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::WalletTopup, 'payment', (string) Str::uuid7(), [
        JournalLine::debit(F::account('1100-gateway-clearing'), 10), JournalLine::credit(F::account('2200-patient-wallet', 'patient'), 10),
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('journal_entries')->insert([
        'book' => 'money_bdt', 'kind' => 'refund', 'source_type' => 'raw', 'source_id' => (string) Str::uuid7(),
        'occurred_at' => '2027-01-15 06:00:00+00', 'reverses_entry_id' => $entry->id,
    ])))->toThrow(QueryException::class, 'journal_entries_reversal_is_correction');
});

it('keeps an account identity fixed but lets finance rename or switch it off', function (): void {
    F::seedChart();
    $id = F::account('4110-consult-revenue');

    expect(fn () => DB::transaction(fn () => DB::table('ledger_accounts')->where('id', $id)->update(['type' => 'expense'])))
        ->toThrow(QueryException::class, 'only name and is_active may change');
    expect(fn () => DB::transaction(fn () => DB::table('ledger_accounts')->where('id', $id)->update(['code' => '4111-other'])))
        ->toThrow(QueryException::class, 'only name and is_active may change');

    DB::table('ledger_accounts')->where('id', $id)->update(['name' => 'Consult revenue (renamed)', 'is_active' => false]);
    expect(DB::table('ledger_accounts')->where('id', $id)->value('name'))->toBe('Consult revenue (renamed)');
});

it('refuses a negative balance written straight into ledger_balances', function (): void {
    TestClock::install();
    F::seedChart();
    $available = F::account('2110-doctor-payable-available', 'doctorA');
    $pending = F::account('2100-doctor-payable-pending', 'doctorA');
    app(LedgerPoster::class)->post(Book::MoneyBdt, EntryKind::EarningsReleased, 'consult', (string) Str::uuid7(), [
        JournalLine::debit($available, 5), JournalLine::credit($pending, 5),
    ]);

    expect(fn () => DB::transaction(fn () => DB::table('ledger_balances')->where('account_id', $pending)->update(['balance' => -1])))
        ->toThrow(QueryException::class, 'may not go below zero');
    expect(F::balance($available))->toBe(-5);
});

it('runs the deferred balance check inside a test when asked (guards the other tests)', function (): void {
    F::seedChart();
    DB::statement("INSERT INTO journal_entries (id, book, kind, source_type, source_id, occurred_at) VALUES ('01a26990-0000-7000-8000-0000000000e1', 'money_bdt', 'refund', 'raw', uuidv7(), now())");
    DB::table('journal_lines')->insert([
        'entry_id' => '01a26990-0000-7000-8000-0000000000e1', 'account_id' => F::account('1000-bank'), 'debit_amount' => 7, 'credit_amount' => 0,
    ]);

    expect(fn () => DB::transaction(fn () => F::runCommitChecksNow()))
        ->toThrow(QueryException::class, 'has 1 line(s), at least 2 needed');
});
