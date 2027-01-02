<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Core\Database\InTransaction;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The transaction of a CMS write (plan-WP-09 decisions 40 to 44). A write called on its own opens a transaction with
 * one retry. A write called inside a transaction the caller already opened runs in it, with no savepoint of its own:
 * at REPEATABLE READ a lock on a row another transaction changed meanwhile fails with a serialization error, and only
 * the outermost transaction can start again with a new snapshot (Laravel retries at level 1 only; from a savepoint
 * the error comes back as a DeadlockException that no level retries). Every CMS write refuses before it writes, so a
 * refusal inside the caller's transaction leaves nothing behind.
 */
final class CmsTransaction
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        return InTransaction::isOpen() ? $work() : DB::transaction($work, 2);
    }
}
