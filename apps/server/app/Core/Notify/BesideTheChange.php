<?php

declare(strict_types=1);

namespace App\Core\Notify;

use App\Core\Database\InTransaction;
use Closure;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes a message in the transaction of the change it tells of, and lets the change stand whatever is wrong with the message: a
 * word in a template that nobody fills, or a row that the database refuses, is reported and ends only the message.
 *
 * A deadlock or a serialization failure goes on to the caller: its transaction runs again, and the message with it. The framework
 * makes a DeadlockException of it inside a transaction; the view of that transaction is old, so nobody may go on in it.
 */
final class BesideTheChange
{
    /**
     * @param  Closure(): mixed  $write
     * @return bool false: it failed and was reported
     */
    public static function write(Closure $write): bool
    {
        try {
            // Inside another transaction this is a savepoint; on its own it runs again by itself.
            DB::transaction($write, 2);
        } catch (Throwable $fault) {
            if (InTransaction::isOpen() && app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($fault)) {
                throw $fault;
            }
            report($fault);

            return false;
        }

        return true;
    }
}
