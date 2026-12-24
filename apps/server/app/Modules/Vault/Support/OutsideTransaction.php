<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * For work that stores a file (plan-WP-18 decision 9): inside a transaction of the caller a rollback would take the `files`
 * row away and leave the object in the bucket, a health file nobody knows.
 */
final class OutsideTransaction
{
    public static function required(string $work): void
    {
        // Not DB::transactionLevel(): the transaction a test is wrapped in is no transaction of the caller.
        if (app('db.transactions')->callbackApplicableTransactions()->isNotEmpty()) {
            throw new LogicException("{$work} stores a file: call it outside a database transaction");
        }
    }
}
