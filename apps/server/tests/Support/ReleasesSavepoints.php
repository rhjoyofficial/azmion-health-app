<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use PDOException;
use WeakMap;

/**
 * Closes the savepoint of every nested DB::transaction() when that level ends.
 *
 * RefreshDatabase runs a test inside one outer transaction, so every DB::transaction() of the app is a nested level: a
 * savepoint. Laravel never releases a savepoint. In a long test hundreds of them stay open, one inside the other, and
 * PostgreSQL looks through all of them for every row it reads: the time of a test grows with the square of its work.
 *
 * This is about tests only. In a request or in a worker DB::transaction() is a real transaction with a real COMMIT; there
 * these savepoints do not exist, so a slow test of this kind says nothing about the app.
 *
 * A release takes nothing away from the test: the rows then belong to the level outside, and a rollback of that level
 * still takes them back. tests/Feature/Core/Database/ReleasesSavepointsTest.php holds these promises.
 *
 * Is a red test red because of this? Run it once with DORODI_KEEP_SAVEPOINTS=1, for example
 * `DORODI_KEEP_SAVEPOINTS=1 php artisan test tests/Feature/...`: then the savepoints stay open, as Laravel leaves them.
 */
trait ReleasesSavepoints
{
    /** Call it after the outer transaction of the test was opened. */
    protected function releaseSavepoints(): void
    {
        if (getenv('DORODI_KEEP_SAVEPOINTS') === '1') {
            return;
        }

        // Only the connections that stand in the outer transaction now. A connection that a race test opens itself is
        // never in here: it commits for real, and what it leaves open is a part of that test.
        $inTestTransaction = new WeakMap;

        foreach ($this->app->make('db')->getConnections() as $connection) {
            if ($connection->transactionLevel() > 0) {
                $inTestTransaction[$connection] = true;
            }
        }

        $levelEnded = function (TransactionCommitted|TransactionRolledBack $event) use ($inTestTransaction): void {
            $connection = $event->connection;

            if (! isset($inTestTransaction[$connection])) {
                return;
            }

            // The test ended its outer transaction itself: what it opens from here on is its own.
            if ($connection->transactionLevel() === 0) {
                unset($inTestTransaction[$connection]);

                return;
            }

            self::releaseSavepoint($connection);
        };

        // The open connections keep this dispatcher, so a later Event::fake() does not switch the two listeners off.
        $events = $this->app->make('events');
        $events->listen(TransactionCommitted::class, $levelEnded);
        $events->listen(TransactionRolledBack::class, $levelEnded);
    }

    private static function releaseSavepoint(Connection $connection): void
    {
        // The event comes after Laravel has counted the level down; its savepoints are named by the level they open.
        $savepoint = 'trans'.($connection->transactionLevel() + 1);

        try {
            // Straight to PDO, as Laravel sets the savepoint: a test that counts queries must not see it.
            $connection->getPdo()->exec('RELEASE SAVEPOINT '.$savepoint);
        } catch (PDOException $e) {
            // 25P02: a statement of this level had failed and its error was caught, so the whole transaction waits for a
            // rollback. PostgreSQL then refuses the release and nothing changes; PDO has no way to ask beforehand. The
            // savepoint stays open, and the test meets the same error at the same place as without this trait.
            if ($e->getCode() !== '25P02') {
                throw $e;
            }
        }
    }
}
