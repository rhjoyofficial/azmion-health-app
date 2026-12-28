<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The base of the tests closes the savepoint of every nested DB::transaction() (Tests\Support\ReleasesSavepoints). These
 * tests hold what it does, and above all what it must leave alone.
 */

const RELEASES_SAVEPOINTS_OTHER = 'releases_savepoints_other';

/** Is this savepoint still open? Asking goes back to it, so ask last. */
function savepointIsOpen(Connection $connection, string $savepoint): bool
{
    $pdo = $connection->getPdo();
    $pdo->exec('SAVEPOINT before_the_question');
    try {
        $pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);

        return true;
    } catch (PDOException $e) {
        expect($e->getCode())->toBe('3B001'); // no such savepoint
        $pdo->exec('ROLLBACK TO SAVEPOINT before_the_question');

        return false;
    }
}

function savepointRow(string $word): void
{
    DB::table('savepoint_rows')->insert(['word' => $word]);
}

/** @return list<string> */
function savepointRows(): array
{
    return DB::table('savepoint_rows')->orderBy('word')->pluck('word')->all();
}

beforeEach(function (): void {
    DB::statement('CREATE TEMPORARY TABLE savepoint_rows (word text NOT NULL)');
});

it('closes the savepoint of a nested transaction at its commit, on every level', function (): void {
    DB::transaction(function (): void {
        DB::transaction(fn () => savepointRow('inner'));
        expect(savepointIsOpen(DB::connection(), 'trans3'))->toBeFalse();
    });

    expect(savepointIsOpen(DB::connection(), 'trans2'))->toBeFalse()
        ->and(savepointRows())->toBe(['inner']);
});

it('closes the savepoint of a nested transaction that was rolled back, and its rows are gone', function (): void {
    savepointRow('before');

    expect(fn () => DB::transaction(function (): void {
        savepointRow('inner');
        throw new LogicException('stop');
    }))->toThrow(LogicException::class, 'stop');

    expect(savepointIsOpen(DB::connection(), 'trans2'))->toBeFalse()
        ->and(savepointRows())->toBe(['before']);
});

it('takes the rows of a released inner level away when an outer level is rolled back', function (): void {
    savepointRow('before');

    DB::beginTransaction();
    savepointRow('outer');
    DB::transaction(function (): void {
        savepointRow('inner');
        DB::transaction(fn () => savepointRow('innermost'));
    });
    expect(savepointRows())->toBe(['before', 'inner', 'innermost', 'outer']);
    DB::rollBack();

    expect(savepointRows())->toBe(['before']);
});

it('says nothing at a nested commit in an aborted transaction: the next statement fails, a rollback repairs it', function (): void {
    savepointRow('before');

    DB::beginTransaction();
    $answer = DB::transaction(function (): string {
        try {
            DB::select('SELECT 1 / 0');
        } catch (QueryException) {
            // The caller goes on as if nothing had happened.
        }

        return 'committed';
    });

    expect($answer)->toBe('committed')
        ->and(fn () => DB::select('SELECT 1'))->toThrow(QueryException::class, '25P02');
    DB::rollBack();

    expect(savepointRows())->toBe(['before']);
});

it('leaves a second connection with its own transaction as it is', function (): void {
    config(['database.connections.'.RELEASES_SAVEPOINTS_OTHER => config('database.connections.'.config('database.default'))]);
    $other = DB::connection(RELEASES_SAVEPOINTS_OTHER);

    try {
        $other->beginTransaction();
        $other->transaction(fn () => $other->select('SELECT 1'));

        expect(savepointIsOpen($other, 'trans2'))->toBeTrue();
    } finally {
        $other->rollBack(0);
        DB::purge(RELEASES_SAVEPOINTS_OTHER);
    }
});

it('leaves the transactions alone that a test opens after it ended the outer one itself', function (): void {
    DB::rollBack();
    expect(DB::transactionLevel())->toBe(0);

    DB::beginTransaction();
    DB::transaction(fn () => DB::select('SELECT 1'));

    expect(savepointIsOpen(DB::connection(), 'trans2'))->toBeTrue();
});

it('is not seen by a test that counts queries', function (): void {
    DB::enableQueryLog();
    DB::transaction(fn () => DB::select('SELECT 1'));

    expect(DB::getQueryLog())->toHaveCount(1);
});

it('goes on under Event::fake()', function (): void {
    Event::fake();
    DB::transaction(fn () => savepointRow('inner'));

    expect(savepointIsOpen(DB::connection(), 'trans2'))->toBeFalse();
});
