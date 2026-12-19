<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;

/*
 * WP-07 round 4 (R17, the retry the actions rely on): DB::transaction(..., 2) runs its work again when PostgreSQL ends
 * it with a serialization failure (SQLSTATE 40001, "could not serialize access due to concurrent update"), so a waiter
 * at REPEATABLE READ starts again with a fresh view. When the failure is raised inside a NESTED transaction (VerifyCode
 * spends codes in one, inside the phone-move confirm), the framework hands it to the outer one as a DeadlockException
 * that has lost the SQLSTATE (its code is 0), and its detector knows a 40001 only by that code. The outer transaction
 * then did not see a concurrency error and gave up: the phone-move confirm answered 500 where it should have run again
 * (PhoneMoveNeighbourRaceTest, the code job of a queue worker at REPEATABLE READ).
 *
 * Real failures, not imitations: two connections of their own (outside the test's own transaction), a scratch table
 * committed for the test and dropped after it; the reader at REPEATABLE READ takes its view, the writer commits a
 * change to the row, the reader then locks the row inside a nested transaction.
 */

function coreRetryConnection(string $name, ?string $isolation): Connection
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = $isolation;
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);

    return DB::connection($name);
}

/**
 * The reader's work: take the view, let the writer change the row on the first run only, then lock the row in a
 * nested transaction. Returns the value it locked.
 */
function coreRetryWork(Connection $reader, Connection $writer, int &$runs): int
{
    $runs++;
    $reader->selectOne('SELECT n FROM core_retry_rows WHERE id = 1');
    if ($runs === 1) {
        $writer->update('UPDATE core_retry_rows SET n = n + 1 WHERE id = 1');
    }

    return $reader->transaction(fn (): int => (int) $reader->selectOne('SELECT n FROM core_retry_rows WHERE id = 1 FOR UPDATE')->n);
}

beforeEach(function (): void {
    $this->reader = coreRetryConnection('core_retry_reader', 'repeatable read');
    $this->writer = coreRetryConnection('core_retry_writer', null);
    $this->writer->statement('DROP TABLE IF EXISTS core_retry_rows');
    $this->writer->statement('CREATE TABLE core_retry_rows (id integer PRIMARY KEY, n integer NOT NULL)');
    $this->writer->insert('INSERT INTO core_retry_rows (id, n) VALUES (1, 0)');
});

afterEach(function (): void {
    if ($this->reader->transactionLevel() > 0) {
        $this->reader->rollBack(0);
    }
    $this->writer->statement('DROP TABLE IF EXISTS core_retry_rows');
    DB::purge('core_retry_reader');
    DB::purge('core_retry_writer');
});

it('Core: a serialization failure inside a nested transaction runs the outer transaction again when it has attempts left', function (): void {
    $runs = 0;
    $reader = $this->reader;
    $writer = $this->writer;

    $locked = $reader->transaction(function () use ($reader, $writer, &$runs): int {
        return coreRetryWork($reader, $writer, $runs);
    }, 2);

    // The second run started with a fresh view: it saw the writer's change and locked the row without a failure.
    expect($runs)->toBe(2)
        ->and($locked)->toBe(1)
        ->and($reader->transactionLevel())->toBe(0);
});

it('Core: with one attempt the same failure still reaches the caller, and the work ran once', function (): void {
    $runs = 0;
    $reader = $this->reader;
    $writer = $this->writer;
    $thrown = null;

    try {
        $reader->transaction(function () use ($reader, $writer, &$runs): int {
            return coreRetryWork($reader, $writer, $runs);
        });
    } catch (Throwable $e) {
        $thrown = $e;
    }

    expect($thrown)->toBeInstanceOf(DeadlockException::class)
        ->and($thrown?->getMessage())->toContain('could not serialize access')
        ->and($runs)->toBe(1)
        ->and($reader->transactionLevel())->toBe(0);
});

it('Core: an error that is no concurrency error inside a nested transaction is never run again', function (): void {
    $runs = 0;
    $reader = $this->reader;
    $thrown = null;

    try {
        $reader->transaction(function () use ($reader, &$runs): void {
            $runs++;
            $reader->transaction(fn () => $reader->insert('INSERT INTO core_retry_rows (id, n) VALUES (1, 0)'));
        }, 2);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // 23505, a unique violation: running it again cannot help.
    expect($thrown?->getMessage())->toContain('23505')
        ->and($runs)->toBe(1);
});
