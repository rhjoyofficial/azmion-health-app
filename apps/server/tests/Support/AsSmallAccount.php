<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * `uses(AsSmallAccount::class)`: every test of the file works as the app does on a server, with an account that owns nothing. Only the queries of
 * a seeder run as the owner, as they do there, whoever calls it.
 */
trait AsSmallAccount
{
    /** Called by the framework after the transaction of the test has begun. */
    protected function setUpAsSmallAccount(): void
    {
        $name = SmallAccount::make();
        SmallAccount::stepIn($name);

        // Straight to PDO, or these would be queries of their own. A seeder that fails is rolled back, and its step to the owner with it.
        $pdo = static fn (): PDO => DB::connection()->getPdo();
        $seeding = false;
        DB::connection()->beforeExecuting(static function () use ($pdo, &$seeding): void {
            $seeding = array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), static fn (array $call): bool => str_starts_with($call['class'] ?? '', 'Database\\Seeders\\'));
            if ($seeding) {
                $pdo()->exec('RESET SESSION AUTHORIZATION');
            }
        });
        DB::listen(static function () use ($pdo, $name, &$seeding): void {
            if ($seeding) {
                $seeding = false;
                $pdo()->exec("SET LOCAL SESSION AUTHORIZATION {$name}");
            }
        });
    }
}
