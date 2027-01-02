<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\RuntimeAccount;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The account the app has on a server, made by the very lines that make it there (infra/server/postgres/runtime-account.sql). It lives in the
 * transaction of the test and is gone with it.
 *
 * On a server it is made before the first table and gets its rights with every new one. Here the tables are there already, so the same rights
 * are given at once.
 */
final class SmallAccount
{
    /** Makes the account and gives back its name. */
    public static function make(): string
    {
        $file = base_path('../../infra/server/postgres/runtime-account.sql');
        if (! is_file($file)) {
            throw new RuntimeException("{$file} is not there: compose.yaml mounts it for the tests");
        }
        $name = 'dorodi_small_'.getmypid();
        $lines = array_filter(file($file) ?: [], static fn (string $line): bool => ! str_starts_with($line, '\\') && ! str_starts_with($line, '--'));
        DB::unprepared(strtr(implode('', $lines), [
            ':"runtime"' => $name,
            ':"DBNAME"' => '"'.DB::connection()->getDatabaseName().'"',
            ":'password'" => "'only for this test'",
        ]));
        DB::unprepared("GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO {$name};
            GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO {$name};");
        RuntimeAccount::settle();

        return $name;
    }

    /** From here on the connection is this account, as if it had signed in with it. SET ROLE would leave the owner behind it in session_user. */
    public static function stepIn(string $name): void
    {
        DB::unprepared("SET LOCAL SESSION AUTHORIZATION {$name}");
    }

    public static function stepOut(): void
    {
        DB::unprepared('RESET SESSION AUTHORIZATION');
    }

    /** @param  Closure(): mixed  $work */
    public static function asOwner(Closure $work): mixed
    {
        $name = (string) DB::scalar('SELECT session_user');
        self::stepOut();
        try {
            return $work();
        } finally {
            self::stepIn($name);
        }
    }
}
