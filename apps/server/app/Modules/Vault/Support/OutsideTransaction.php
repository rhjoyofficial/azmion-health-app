<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Core\Database\InTransaction;
use LogicException;

/**
 * For work that stores a file (plan-WP-18 decision 9): inside a transaction of the caller a rollback would take the `files`
 * row away and leave the object in the bucket, a health file nobody knows.
 */
final class OutsideTransaction
{
    public static function required(string $work): void
    {
        if (InTransaction::isOpen()) {
            throw new LogicException("{$work} stores a file: call it outside a database transaction");
        }
    }
}
