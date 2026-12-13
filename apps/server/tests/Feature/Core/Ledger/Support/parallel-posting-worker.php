<?php

declare(strict_types=1);

/*
 * One worker process of ParallelPostingTest: boots the app on the TEST database, says "ready", waits
 * for the go file, then posts entries through LedgerPoster as fast as it can (each call its own
 * transaction) and prints, as JSON, how much it moved on each account.
 *
 * Usage: php parallel-posting-worker.php <worker number> <entry count> <go file> <accounts json>
 */

use App\Core\Ledger\AccountType;
use App\Core\Ledger\Book;
use App\Core\Ledger\EntryKind;
use App\Core\Ledger\JournalLine;
use App\Core\Ledger\LedgerPoster;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;

// Only as a script: when a test runner merely includes this file, do nothing.
if (PHP_SAPI !== 'cli' || realpath((string) ($_SERVER['argv'][0] ?? '')) !== __FILE__) {
    return;
}

[, $worker, $count, $goFile, $accountsJson] = $_SERVER['argv'];
$base = dirname(__DIR__, 5);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Never touch any database but the one the test named.
if (config('database.connections.'.config('database.default').'.database') !== getenv('LEDGER_WORKER_DB')) {
    fwrite(STDERR, "worker {$worker}: wrong database\n");
    exit(2);
}

/** @var array<string, array{id: string, type: string}> $accounts */
$accounts = json_decode($accountsJson, true, flags: JSON_THROW_ON_ERROR);
$id = fn (string $name): string => $accounts[$name]['id'];
$poster = $app->make(LedgerPoster::class);

fwrite(STDOUT, "ready\n");
for ($wait = 0; ! file_exists($goFile); $wait++) {
    if ($wait > 30_000) {
        fwrite(STDERR, "worker {$worker}: no go signal\n");
        exit(3);
    }
    usleep(2_000);
}

mt_srand(1000 + (int) $worker);
$moved = array_fill_keys(array_keys($accounts), 0);
for ($i = 0; $i < (int) $count; $i++) {
    $x = mt_rand(1, 5000);
    $y = mt_rand(1, 5000);
    // Five shapes over the same five accounts, lines deliberately in different orders, so without
    // ordered locks two workers would take the same rows in opposite orders.
    $lines = match (mt_rand(0, 4)) {
        0 => [['revenue', 'credit', $x], ['clearing', 'debit', $x]],
        1 => [['coupon', 'debit', $x], ['bank', 'debit', $y], ['wallet', 'credit', $x + $y]],
        2 => [['wallet', 'credit', $x], ['clearing', 'debit', $x]],
        3 => [['bank', 'debit', $x], ['clearing', 'credit', $x]],
        default => [['wallet', 'credit', $y], ['revenue', 'credit', $x], ['coupon', 'debit', $x], ['bank', 'debit', $y]],
    };

    try {
        $poster->post(Book::MoneyBdt, EntryKind::CheckoutSettled, 'parallel_test', (string) Str::uuid7(), array_map(
            fn (array $l): JournalLine => JournalLine::{$l[1]}($id($l[0]), $l[2]),
            $lines,
        ));
    } catch (Throwable $e) {
        // Laravel's console handler would print the error and still exit 0: fail loudly instead.
        fwrite(STDERR, "worker {$worker}, entry {$i}: ".$e->getMessage()."\n");
        exit(1);
    }

    foreach ($lines as [$name, $side, $amount]) {
        $moved[$name] += AccountType::from($accounts[$name]['type'])
            ->balanceChange($side === 'debit' ? $amount : 0, $side === 'credit' ? $amount : 0);
    }
}

fwrite(STDOUT, json_encode(['worker' => (int) $worker, 'posted' => (int) $count, 'moved' => $moved], JSON_THROW_ON_ERROR)."\n");
