<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Two connections that commit, for the races of WP-11 group C, at READ COMMITTED and at REPEATABLE READ. The order is fixed
 * without a clock, as in Wp11RaceTest: FIRST writes on the parent's connection and stays uncommitted; SECOND runs in a forked
 * child until the database says that it waits for a lock (or it is done); only then FIRST commits.
 *
 * Every row a race commits is made after the marker and is removed by down().
 */
final class RacePair
{
    public const array LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

    public const string SERIALIZATION = '40001';

    private const string FIRST = 'race_pair_first';

    private const string WATCH = 'race_pair_watch';

    private const string CHILD = 'race_pair_child';

    private readonly string $marker;

    private readonly bool $seeded;

    public function __construct()
    {
        $this->marker = (string) Str::uuid7();
        usleep(2_000);
        $default = config('database.default');
        foreach ([self::FIRST, self::WATCH] as $name) {
            config(["database.connections.{$name}" => config("database.connections.{$default}")]);
            DB::purge($name);
        }
        // The child reads the settings on its own connection, so the definitions are committed too, unless they are there.
        $this->seeded = $this->committed(function (): bool {
            $missing = DB::table('setting_definitions')->doesntExist();
            if ($missing) {
                (new SettingDefinitionSeeder)->run();
            }

            return $missing;
        });
    }

    public function down(): void
    {
        DB::connection(self::FIRST)->rollBack(0);
        $pdo = DB::connection(self::FIRST)->getPdo();
        $pdo->exec('SET session_replication_role = replica');
        $tables = $pdo->query("SELECT c.relname FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
            WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
        RaceDoctors::delete($pdo, $this->marker);
        foreach ($tables as $table) {
            $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
        }
        // The id of an order is made of its login and its page, so it can sort before the marker; the login is always new.
        $pdo->prepare('DELETE FROM service_orders WHERE ordered_by >= ?::uuid')->execute([$this->marker]);
        // The grants have no id of their own, and with the foreign keys asleep nothing takes them along.
        $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$this->marker, $this->marker]);
        // They have no id either, and nothing else is committed there: a key left behind is counted by a test of the notices.
        $pdo->exec('DELETE FROM notice_keys');
        if ($this->seeded) {
            $pdo->exec('DELETE FROM setting_definitions');
        }
        DB::purge(self::FIRST);
        DB::purge(self::WATCH);
    }

    /** Runs $work with the parent's race connection as the default one, so fixtures and Actions write and read there. */
    public function on(Closure $work): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::FIRST);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function committed(Closure $work): mixed
    {
        return $this->on(fn (): mixed => DB::transaction($work));
    }

    /**
     * The race itself.
     *
     * @return array{waited: bool, value: mixed, error: string|null} what $second did: its value, or a problem code, a SQLSTATE
     */
    public function race(string $level, Closure $first, Closure $second): array
    {
        $one = DB::connection(self::FIRST);
        $one->beginTransaction();
        $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
        $this->on($first);

        [$socket, $pid] = $this->child($level, $second);
        $backend = (int) trim((string) fgets($socket));
        $waited = false;
        $deadline = hrtime(true) + 15_000_000_000;
        stream_set_blocking($socket, false);
        $answer = '';
        while (hrtime(true) < $deadline) {
            $answer .= (string) stream_get_contents($socket);
            if ($answer !== '' || feof($socket)) {
                break;
            }
            if ($waited = DB::connection(self::WATCH)->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
                break;
            }
            usleep(2_000);
        }

        $one->commit();
        stream_set_blocking($socket, true);
        $answer .= (string) stream_get_contents($socket);
        fclose($socket);
        pcntl_waitpid($pid, $status);

        return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * The race, and at REPEATABLE READ the rule that a loser with a serialization error does its work once more, by itself.
     *
     * @return array{waited: bool, value: mixed, error: string|null}
     */
    public function raceThenAgain(string $level, Closure $first, Closure $second): array
    {
        $answer = $this->race($level, $first, $second);
        if ($level === 'REPEATABLE READ' && $answer['error'] === self::SERIALIZATION) {
            $answer = ['waited' => $answer['waited'], ...self::outcome(fn (): mixed => $this->committed($second))];
        }

        return $answer;
    }

    /** @return array{value: mixed, error: string|null} */
    public static function outcome(Closure $work): array
    {
        try {
            return ['value' => $work(), 'error' => null];
        } catch (Throwable $e) {
            if (property_exists($e, 'problem') && is_string($e->problem)) {
                return ['value' => null, 'error' => $e->problem];
            }
            // A serialization failure inside a transaction arrives as another class with the driver's error behind it.
            for ($cause = $e; $cause !== null && (! $cause instanceof PDOException || $cause instanceof DeadlockException); $cause = $cause->getPrevious()) {
            }

            return ['value' => null, 'error' => $cause instanceof PDOException ? (string) $cause->getCode() : $e::class.': '.$e->getMessage()];
        }
    }

    /** @return array{0: resource, 1: int} the child's socket and process id */
    private function child(string $level, Closure $work): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
        $pid = pcntl_fork();
        if ($pid !== 0) {
            fclose($pair[1]);

            return [$pair[0], $pid];
        }

        // The child never touches the inherited connections and ends with SIGKILL, so none of them is closed under the parent.
        fclose($pair[0]);
        $inherited = array_map(fn ($connection): array => [$connection->getRawPdo(), $connection->getRawReadPdo()], DB::getConnections());
        $result = ['value' => null, 'error' => 'the child gave no answer'];
        try {
            config(['database.connections.'.self::CHILD => [...config('database.connections.'.self::FIRST), 'isolation_level' => strtolower($level)]]);
            DB::setDefaultConnection(self::CHILD);
            DB::statement("SET lock_timeout = '10s'");
            fwrite($pair[1], DB::scalar('SELECT pg_backend_pid()')."\n");
            $result = self::outcome(fn (): mixed => DB::transaction($work));
        } finally {
            fwrite($pair[1], json_encode($result, JSON_THROW_ON_ERROR));
            fflush($pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1); // not reached
    }
}
