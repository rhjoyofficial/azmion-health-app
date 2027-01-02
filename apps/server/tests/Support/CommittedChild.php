<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Runs work that must COMMIT, outside the RefreshDatabase transaction (plan-WP-09 decision 5b, review R5): one forked
 * child (pcntl) on its own connection with no open transaction, a serializing file cache in a folder of its own. The
 * house pattern of the WP-07 race tests: the child never touches the inherited sockets and ends with SIGKILL, so no
 * destructor closes the parent's session. The child returns plain values (JSON); the parent makes the assertions.
 *
 * Everything the child committed is removed afterwards by cleanUp(): every row with a uuid id from the marker on, in
 * every table, and the setting definitions it named, with triggers off for that cleanup session only.
 */
final class CommittedChild
{
    public const string CONNECTION = 'committed_child';

    private const string CLEANUP = 'committed_cleanup';

    /** A uuid7 taken before the child starts: every row the child commits has a later id. */
    public static function marker(): string
    {
        $marker = (string) Str::uuid7();
        usleep(2_000); // ids made in the database's own clock fall in a later millisecond

        return $marker;
    }

    /**
     * @param  Closure(): array<string, mixed>  $work
     * @return array<string, mixed> what $work returned
     */
    public static function run(string $cacheDir, Closure $work): array
    {
        $config = config('database.connections.'.config('database.default'));
        config(['database.connections.'.self::CONNECTION => $config]);
        DB::purge(self::CONNECTION);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('CommittedChild: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('CommittedChild: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            self::child($pair[1], $cacheDir, $work);
        }
        fclose($pair[1]);
        $answer = trim((string) stream_get_contents($pair[0]));
        fclose($pair[0]);
        pcntl_waitpid($pid, $status);

        if (! str_starts_with($answer, '{')) {
            throw new RuntimeException('CommittedChild: '.$answer);
        }

        /** @var array<string, mixed> $values */
        $values = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);

        return $values;
    }

    /** @param  list<string>  $definitionKeys */
    public static function cleanUp(string $marker, string $cacheDir, array $definitionKeys = []): void
    {
        $config = config('database.connections.'.config('database.default'));
        config(['database.connections.'.self::CLEANUP => $config]);
        DB::purge(self::CLEANUP);
        $pdo = DB::connection(self::CLEANUP)->getPdo();

        $pdo->exec("SET lock_timeout = '10s'");
        $pdo->exec('SET session_replication_role = replica');
        try {
            if ($definitionKeys !== []) {
                $list = '{'.implode(',', $definitionKeys).'}';
                foreach (['setting_changes', 'settings', 'setting_definitions'] as $table) {
                    $pdo->prepare("DELETE FROM {$table} WHERE key = ANY(?::text[])")->execute([$list]);
                }
            }
            $tables = $pdo->query("SELECT c.relname FROM pg_class c
                JOIN pg_namespace n ON n.oid = c.relnamespace
                JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
                WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
            RaceDoctors::delete($pdo, $marker);
            foreach ($tables as $table) {
                $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$marker]);
            }
        } finally {
            $pdo->exec('SET session_replication_role = DEFAULT');
            DB::purge(self::CLEANUP);
            File::deleteDirectory($cacheDir);
        }
    }

    /** Changes rows behind a cache's back, with the guards off for this one session (a raw change, not an Action). */
    public static function rawChange(string $sql, array $bindings = []): void
    {
        $config = config('database.connections.'.config('database.default'));
        config(['database.connections.'.self::CLEANUP => $config]);
        DB::purge(self::CLEANUP);
        $pdo = DB::connection(self::CLEANUP)->getPdo();
        $pdo->exec('SET session_replication_role = replica');
        try {
            $pdo->prepare($sql)->execute($bindings);
        } finally {
            $pdo->exec('SET session_replication_role = DEFAULT');
            DB::purge(self::CLEANUP);
        }
    }

    /** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
    private static function child(mixed $socket, string $cacheDir, Closure $work): never
    {
        $inherited = [];
        foreach (DB::getConnections() as $connection) {
            $inherited[] = $connection->getRawPdo();
            $inherited[] = $connection->getRawReadPdo();
        }
        $answer = 'error: no result';
        try {
            DB::setDefaultConnection(self::CONNECTION);
            DB::connection(self::CONNECTION)->statement("SET lock_timeout = '10s'");
            config(['cache.default' => 'file', 'cache.stores.file.path' => $cacheDir]);
            Cache::forgetDriver('file');

            $answer = json_encode($work(), JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $answer = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
        } finally {
            fwrite($socket, $answer);
            fflush($socket);
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1); // not reached
    }
}
