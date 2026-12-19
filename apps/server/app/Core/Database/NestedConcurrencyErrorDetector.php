<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Throwable;

/**
 * Laravel's detector, plus the DeadlockException its own nested transactions throw (plan-WP-09 decision 4).
 *
 * A serialization failure (40001) inside a nested DB::transaction() is rethrown by Laravel as a DeadlockException
 * with code 0 and the PostgreSQL message, which the stock detector does not recognise, so the OUTER transaction never
 * ran again even with attempts left: a settings save nested in a brand save, or a save racing the delete of its
 * scope target at REPEATABLE READ, ended in a 500 instead of the clean second attempt (stale write, refused target).
 * PostgreSQL aborts the whole transaction on such a failure, so retrying the outermost one is the only correct answer;
 * a nested level still passes it up, as before.
 */
final class NestedConcurrencyErrorDetector implements ConcurrencyErrorDetectorContract
{
    public function __construct(private readonly ConcurrencyErrorDetector $stock = new ConcurrencyErrorDetector) {}

    public function causedByConcurrencyError(Throwable $e): bool
    {
        if ($e instanceof DeadlockException) {
            return true;
        }

        return $this->stock->causedByConcurrencyError($e);
    }
}
