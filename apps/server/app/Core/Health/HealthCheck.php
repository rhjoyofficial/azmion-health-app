<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * One dependency the server needs (database, cache, file store, ...).
 * run() returns when the dependency works and throws when it does not.
 */
interface HealthCheck
{
    /** Short, stable name shown in the health answer, for example "database". */
    public function name(): string;

    public function run(): void;
}
