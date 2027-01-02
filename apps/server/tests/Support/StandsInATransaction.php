<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\InTransaction;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * RefreshDatabase runs a test inside one transaction that no request and no job ever has. Without this, whatever the app does outside
 * of a transaction looks as if it stood in one, and a guard such as "a lock holds only inside a transaction" can never fail: on
 * 2 January 2027 a laboratory could not send a single report, and every test was green.
 *
 * So the base of the tests tells InTransaction on which level the test itself stands. Each connection has its own: one that a race
 * test opens begins at nothing, as in the app. tests/Feature/Core/Database/InTransactionTest.php holds these promises.
 */
trait StandsInATransaction
{
    /** Call it after the outer transaction of the test was opened. */
    protected function standInATransaction(): void
    {
        foreach ($this->app->make('db')->getConnections() as $connection) {
            InTransaction::testStandsOn($connection, $connection->transactionLevel());
        }

        // A test may end its outer transaction itself; what it opens from there on is a real one.
        $levelEnded = static function (TransactionCommitted|TransactionRolledBack $event): void {
            InTransaction::testStandsOn($event->connection, min($event->connection->transactionLevel(), InTransaction::levelOfTheTest($event->connection)));
        };
        // The open connections keep this dispatcher, so a later Event::fake() does not switch the two listeners off.
        $events = $this->app->make('events');
        $events->listen(TransactionCommitted::class, $levelEnded);
        $events->listen(TransactionRolledBack::class, $levelEnded);
    }
}
