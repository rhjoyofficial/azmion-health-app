<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\ConcurrencyErrorDetector;
use Throwable;

/**
 * The framework's test for "this transaction may be run again" (DB::transaction($work, $attempts)), which also sees a
 * serialization failure that was raised inside a NESTED transaction (WP-07 round 4, R17).
 *
 * Why: a nested transaction that fails for a concurrency reason hands the failure to the outer one as a
 * DeadlockException built with the code 0 (the SQLSTATE '40001' is a string and is dropped), and the framework's own
 * detector knows a serialization failure only by that code; "deadlock detected" (40P01) it also knows by the message.
 * So the outer transaction did not run a 40001 again, although every Action that passes attempts 2 is written to be
 * run again with a fresh view (PhoneMoveNeighbourRaceTest: the phone-move confirm at REPEATABLE READ, whose codes
 * are spent in VerifyCode's nested transaction). Here the exception and the ones it wraps are each asked; nothing
 * else changes. Bound in CoreServiceProvider; NestedSerializationRetryTest holds it with real failures.
 */
final class NestedConcurrencyErrorDetector extends ConcurrencyErrorDetector
{
    public function causedByConcurrencyError(Throwable $e): bool
    {
        for ($seen = $e; $seen !== null; $seen = $seen->getPrevious()) {
            if (parent::causedByConcurrencyError($seen)) {
                return true;
            }
        }

        return false;
    }
}
