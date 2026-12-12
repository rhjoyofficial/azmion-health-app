<?php

declare(strict_types=1);

use App\Core\Ledger\BalanceAudit;
use App\Core\Ledger\Book;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Feature\Core\Ledger\LedgerFixtures as F;

/*
 * Real concurrency (plan-WP-02 step 8). The test transaction of RefreshDatabase is invisible to other
 * connections, so this file works with COMMITTED data on its own connection and cleans up by TRUNCATE
 * (entries are append-only, DELETE is refused). Rule for this file: never touch the ledger tables on
 * the default connection, or that connection's locks would block the TRUNCATE of this same process.
 */

const LEDGER_PARALLEL_WORKERS = 6;
const LEDGER_PARALLEL_ENTRIES = 60;

beforeEach(function (): void {
    $this->db = F::separateConnection('ledger_parallel');
    ledgerParallelWipe($this->db);
});

afterEach(function (): void {
    ledgerParallelWipe($this->db);
    $this->db->disconnect();
});

function ledgerParallelWipe(Connection $db): void
{
    // The ledger refuses TRUNCATE (append-only triggers). Test cleanup only: replica role skips ordinary triggers
    // for this one session (the local database user is a superuser and may set it), then the role goes back.
    $db->statement('SET session_replication_role = replica');
    try {
        $db->statement('TRUNCATE ledger_balances, journal_lines, journal_entries, ledger_accounts CASCADE');
    } finally {
        $db->statement('SET session_replication_role = DEFAULT');
    }
}

/** @return array<string, array{id: string, type: string}> */
function ledgerParallelAccounts(Connection $db): array
{
    $chart = [
        'bank' => ['1000-bank', 'asset'],
        'clearing' => ['1100-gateway-clearing', 'asset'],
        'wallet' => ['2200-patient-wallet', 'liability'],
        'revenue' => ['4110-consult-revenue', 'revenue'],
        'coupon' => ['5105-coupon-promo-expense', 'expense'],
    ];
    $owner = (string) Str::uuid7();
    $accounts = [];
    foreach ($chart as $name => [$code, $type]) {
        $id = (string) Str::uuid7();
        $isWallet = $name === 'wallet';
        $db->table('ledger_accounts')->insert([
            'id' => $id, 'book' => 'money_bdt', 'code' => $code, 'name' => $code, 'type' => $type,
            'owner_type' => $isWallet ? 'user' : null, 'owner_id' => $isWallet ? $owner : null,
        ]);
        $accounts[$name] = ['id' => $id, 'type' => $type];
    }

    return $accounts;
}

function ledgerParallelDeadlocks(Connection $db): int
{
    $db->statement('SELECT pg_stat_clear_snapshot()');

    return (int) $db->selectOne('SELECT deadlocks FROM pg_stat_database WHERE datname = current_database()')->deadlocks;
}

it('posts from 6 processes at once on the same accounts without deadlock or a lost taka', function (): void {
    $accounts = ledgerParallelAccounts($this->db);
    $database = (string) $this->db->getDatabaseName();
    $goFile = sys_get_temp_dir().'/ledger-go-'.Str::uuid7();
    $deadlocksBefore = ledgerParallelDeadlocks($this->db);

    $workers = [];
    for ($w = 1; $w <= LEDGER_PARALLEL_WORKERS; $w++) {
        $process = new Process(
            [PHP_BINARY, __DIR__.'/Support/parallel-posting-worker.php', (string) $w, (string) LEDGER_PARALLEL_ENTRIES, $goFile, json_encode($accounts, JSON_THROW_ON_ERROR)],
            base_path(),
            [
                'APP_ENV' => 'testing', 'DB_DATABASE' => $database, 'LEDGER_WORKER_DB' => $database, 'DB_URL' => '',
                'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null',
                'PULSE_ENABLED' => 'false', 'TELESCOPE_ENABLED' => 'false', 'NIGHTWATCH_ENABLED' => 'false',
            ],
            null,
            120,
        );
        $process->start();
        $workers[$w] = $process;
    }

    // Start line: release all workers together once every one has booted.
    try {
        for ($i = 0; $i < 6000; $i++) {
            $ready = array_filter($workers, fn (Process $p): bool => str_contains($p->getOutput(), "ready\n"));
            $dead = array_filter($workers, fn (Process $p): bool => ! $p->isRunning());
            if (count($ready) === count($workers) || $dead !== []) {
                break;
            }
            usleep(10_000);
        }
        touch($goFile);
        foreach ($workers as $process) {
            $process->wait();
        }
    } finally {
        @unlink($goFile);
    }

    $expected = array_fill_keys(array_keys($accounts), 0);
    $posted = 0;
    foreach ($workers as $w => $process) {
        expect($process->getExitCode())->toBe(0, "worker {$w} failed: ".$process->getErrorOutput().$process->getOutput());
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
        /** @var array{posted: int, moved: array<string, int>} $report */
        $report = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
        $posted += $report['posted'];
        foreach ($report['moved'] as $name => $amount) {
            $expected[$name] += $amount;
        }
    }

    $actual = [];
    foreach ($accounts as $name => $account) {
        $actual[$name] = F::balance($account['id'], $this->db);
    }
    $entries = (int) $this->db->table('journal_entries')->count();
    $distinctSeq = (int) $this->db->table('journal_entries')->distinct()->count('seq');
    $deadlocks = ledgerParallelDeadlocks($this->db) - $deadlocksBefore;
    $audit = new BalanceAudit('ledger_parallel');

    fwrite(STDERR, PHP_EOL.sprintf('[ledger] parallel: %d workers, %d entries committed, deadlocks %d, balances %s',
        count($workers), $entries, $deadlocks, json_encode($actual)).PHP_EOL);

    expect($posted)->toBe(LEDGER_PARALLEL_WORKERS * LEDGER_PARALLEL_ENTRIES)
        ->and($entries)->toBe($posted)
        ->and($distinctSeq)->toBe($posted)
        ->and($actual)->toBe($expected)
        ->and($audit->differences())->toBe([])
        ->and($audit->trialBalance(Book::MoneyBdt))->toBe(0)
        ->and($deadlocks)->toBe(0);
});

it('refuses a line added later to an entry of an earlier, committed transaction', function (): void {
    $accounts = ledgerParallelAccounts($this->db);
    $entry = (string) Str::uuid7();

    $this->db->transaction(function (Connection $db) use ($accounts, $entry): void {
        $db->insert("INSERT INTO journal_entries (id, book, kind, source_type, source_id, occurred_at) VALUES (?, 'money_bdt', 'checkout_settled', 'raw', uuidv7(), now())", [$entry]);
        $db->table('journal_lines')->insert([
            ['entry_id' => $entry, 'account_id' => $accounts['clearing']['id'], 'debit_amount' => 100, 'credit_amount' => 0],
            ['entry_id' => $entry, 'account_id' => $accounts['revenue']['id'], 'debit_amount' => 0, 'credit_amount' => 100],
        ]);
    });

    // A balanced pair, but added afterwards: that would be an edit of a posted entry.
    expect(fn () => $this->db->transaction(fn (Connection $db) => $db->table('journal_lines')->insert([
        ['entry_id' => $entry, 'account_id' => $accounts['clearing']['id'], 'debit_amount' => 900, 'credit_amount' => 0],
        ['entry_id' => $entry, 'account_id' => $accounts['revenue']['id'], 'debit_amount' => 0, 'credit_amount' => 900],
    ])))->toThrow(QueryException::class, 'lines can only be added in the transaction that created it');

    expect((int) $this->db->table('journal_lines')->where('entry_id', $entry)->sum('debit_amount'))->toBe(100);
});
