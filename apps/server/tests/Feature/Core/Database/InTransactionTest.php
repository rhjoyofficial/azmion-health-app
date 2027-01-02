<?php

declare(strict_types=1);

use App\Core\Database\InTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * The one question "are we inside a transaction", which every guard of the app asks. It must say no inside the transaction that
 * RefreshDatabase puts around a test, or no test ever sees a lock that is taken outside of one (finding 42 of the walk).
 */

const IN_TRANSACTION_OTHER = 'in_transaction_other';

it('says no in the transaction of the test alone, and the guard throws with the words it was given', function (): void {
    expect(DB::transactionLevel())->toBe(1)
        ->and(InTransaction::isOpen())->toBeFalse()
        ->and(fn () => InTransaction::assert('a lock holds only inside a transaction'))->toThrow(LogicException::class, 'a lock holds only inside a transaction');
});

it('says yes in a transaction of the app, on every level, and no again after it', function (): void {
    DB::transaction(function (): void {
        InTransaction::assert('one');
        DB::transaction(fn () => InTransaction::assert('two'));
        InTransaction::assert('still one');
    });
    expect(InTransaction::isOpen())->toBeFalse();

    expect(fn () => DB::transaction(fn () => throw new DomainException('stop')))->toThrow(DomainException::class)
        ->and(InTransaction::isOpen())->toBeFalse();
});

it('goes on under Event::fake()', function (): void {
    Event::fake();
    DB::transaction(fn () => InTransaction::assert('inside'));
    expect(InTransaction::isOpen())->toBeFalse();
    DB::rollBack();
    DB::beginTransaction();
    expect(InTransaction::isOpen())->toBeTrue();
});

it('counts from nothing once the test has ended its own transaction, as in a request', function (): void {
    DB::rollBack();
    expect(DB::transactionLevel())->toBe(0)->and(InTransaction::isOpen())->toBeFalse();

    DB::transaction(function (): void {
        expect(DB::transactionLevel())->toBe(1)->and(InTransaction::isOpen())->toBeTrue();
    });
    expect(InTransaction::isOpen())->toBeFalse();
});

it('asks the connection that is named, and one that a test opens itself begins at nothing', function (): void {
    config(['database.connections.'.IN_TRANSACTION_OTHER => config('database.connections.'.config('database.default'))]);
    $other = DB::connection(IN_TRANSACTION_OTHER);

    try {
        expect(InTransaction::isOpen(IN_TRANSACTION_OTHER))->toBeFalse();
        $other->beginTransaction();
        expect(InTransaction::isOpen(IN_TRANSACTION_OTHER))->toBeTrue()
            ->and(InTransaction::isOpen())->toBeFalse();
    } finally {
        $other->rollBack(0);
        DB::purge(IN_TRANSACTION_OTHER);
    }
});
