<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use WeakMap;

/**
 * Is a transaction open? The one place that asks (tests/Architecture/InTransactionTest.php), because DB::transactionLevel() also counts
 * the transaction that RefreshDatabase puts around every test: a guard that asks it can never fail there, and a lock that is taken
 * outside of a transaction is met first by a user (finding 42 of the walk, 2 January 2027).
 */
final class InTransaction
{
    /** @var WeakMap<Connection, int>|null only in tests: the level on which the test itself stands */
    private static ?WeakMap $tests = null;

    /** @throws LogicException when nothing holds the lock or the answer until the caller has written */
    public static function assert(string $why): void
    {
        if (! self::isOpen()) {
            throw new LogicException($why);
        }
    }

    public static function isOpen(?string $connection = null): bool
    {
        $db = DB::connection($connection);

        return $db->transactionLevel() > self::levelOfTheTest($db);
    }

    /** Nothing in the app itself. */
    public static function levelOfTheTest(Connection $db): int
    {
        return self::$tests !== null && isset(self::$tests[$db]) ? self::$tests[$db] : 0;
    }

    /** For the base of the tests alone (Tests\Support\StandsInATransaction). */
    public static function testStandsOn(Connection $db, int $level): void
    {
        self::$tests ??= new WeakMap;
        self::$tests[$db] = $level;
    }
}
