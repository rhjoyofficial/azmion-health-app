<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\StaleWrite;
use App\Modules\Doctors\Support\DoctorProblem;
use Closure;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Database\Seeders\Foundation\PermissionCatalogueSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Two connections that commit, for the races of WP-11 group B, in the order of Wp11RaceTest (its helpers are global functions
 * of that file, so they are not there when a race of this group runs alone): FIRST writes on the parent's race connection and
 * stays uncommitted, SECOND runs in a forked child until the database says that it waits, then FIRST commits.
 */
final class ReviewRaces
{
    public const array LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

    private const string FIRST = 'wp11b_first';

    private const string WATCH = 'wp11b_watch';

    private const string CHILD = 'wp11b_child';

    private const string SERIALIZATION = '40001';

    private function __construct(private readonly string $marker, private readonly bool $ownsDefinitions) {}

    /** The marker comes first and from the real clock: every row of the race sorts after it. */
    public static function open(string $marker): self
    {
        $default = config('database.default');
        foreach ([self::FIRST, self::WATCH] as $name) {
            config(["database.connections.{$name}" => config("database.connections.{$default}")]);
            DB::purge($name);
        }
        // The child reads settings, roles and permissions on a connection of its own, so they are committed.
        $owns = self::committed(function (): bool {
            if (DB::table('permissions')->doesntExist()) {
                (new PermissionCatalogueSeeder)->run();
            }
            $missing = DB::table('setting_definitions')->doesntExist();
            if ($missing) {
                (new SettingDefinitionSeeder)->run();
            }

            return $missing;
        });

        return new self($marker, $owns);
    }

    /** Runs $work on the parent's race connection, so fixtures and Actions write there. */
    public static function onFirst(Closure $work): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::FIRST);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public static function committed(Closure $work): mixed
    {
        return self::onFirst(fn (): mixed => DB::transaction($work));
    }

    /**
     * The race. At REPEATABLE READ the loser fails with a serialization error, leaves nothing behind and then does its work
     * once more by itself; `value` and `error` say how it ended.
     *
     * @param  Closure(): mixed  $written  what $second would leave behind
     * @return array{waited: bool, value: mixed, error: string|null}
     */
    public static function run(string $level, Closure $first, Closure $second, Closure $written): array
    {
        $before = null;
        $answer = self::race($level, function () use ($first, $written, &$before): void {
            $first();
            $before = $written();
        }, $second);

        if ($level === 'REPEATABLE READ' && $answer['error'] === self::SERIALIZATION) {
            expect(self::onFirst($written))->toEqual($before, 'the loser left something behind');
            $answer = [...$answer, ...self::answerOf(fn (): mixed => self::committed($second))];
        }

        return $answer;
    }

    /**
     * The circle of a deadlock: FIRST takes only its first lock, SECOND starts and waits, and only then FIRST goes on with the
     * rest of its work. Had SECOND taken a row that FIRST still needs, each would wait for the other and the database would end
     * one of them (40P01). At REPEATABLE READ the loser does its work once more, as in run().
     *
     * @return array{waited: bool, value: mixed, error: string|null, first: array{value: mixed, error: string|null}}
     */
    public static function circle(string $level, Closure $firstLock, Closure $firstWork, Closure $second): array
    {
        $first = ['value' => null, 'error' => 'not reached'];
        $answer = self::race($level, $firstLock, $second, function () use ($firstWork, &$first): void {
            $first = self::answerOf(fn (): mixed => DB::transaction($firstWork));
        });
        if ($level === 'REPEATABLE READ' && $answer['error'] === self::SERIALIZATION) {
            $answer = [...$answer, ...self::answerOf(fn (): mixed => self::committed($second))];
        }

        return [...$answer, 'first' => $first];
    }

    public function close(): void
    {
        DB::connection(self::FIRST)->rollBack(0);
        $pdo = DB::connection(self::FIRST)->getPdo();
        $pdo->exec('SET session_replication_role = replica');
        $pdo->prepare('DELETE FROM role_permissions WHERE role_id >= ?::uuid OR permission_id >= ?::uuid')->execute([$this->marker, $this->marker]);
        $tables = $pdo->query("SELECT c.relname FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
            WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
        RaceDoctors::delete($pdo, $this->marker);
        foreach ($tables as $table) {
            $pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
        }
        foreach (['doctor_specialities', 'doctor_calendars'] as $table) {
            $pdo->prepare("DELETE FROM {$table} WHERE doctor_id >= ?::uuid")->execute([$this->marker]);
        }
        $pdo->prepare('DELETE FROM staff_profiles WHERE user_id >= ?::uuid')->execute([$this->marker]);
        if ($this->ownsDefinitions) {
            $pdo->exec('DELETE FROM setting_definitions');
        }
        DB::purge(self::FIRST);
        DB::purge(self::WATCH);
    }

    /**
     * @param  (Closure(): void)|null  $whileItWaits  more work of FIRST, once SECOND waits
     * @return array{waited: bool, value: mixed, error: string|null}
     */
    private static function race(string $level, Closure $first, Closure $second, ?Closure $whileItWaits = null): array
    {
        $one = DB::connection(self::FIRST);
        $one->beginTransaction();
        $one->statement("SET TRANSACTION ISOLATION LEVEL {$level}");
        self::onFirst($first);

        [$socket, $pid] = self::child($level, $second);
        $backend = (int) trim((string) fgets($socket));
        stream_set_blocking($socket, false);
        $waited = false;
        $answer = '';
        $deadline = hrtime(true) + 15_000_000_000;
        while (hrtime(true) < $deadline) {
            $answer .= (string) stream_get_contents($socket);
            if ($answer !== '' || feof($socket)) {
                break;
            }
            if ($waited = (bool) DB::connection(self::WATCH)->scalar('SELECT cardinality(pg_blocking_pids(?)) > 0', [$backend])) {
                break;
            }
            usleep(2_000);
        }

        if ($whileItWaits !== null) {
            self::onFirst($whileItWaits);
        }
        $one->commit();
        stream_set_blocking($socket, true);
        $answer .= (string) stream_get_contents($socket);
        fclose($socket);
        pcntl_waitpid($pid, $status);

        return ['waited' => $waited, ...json_decode($answer, true, flags: JSON_THROW_ON_ERROR)];
    }

    /** @return array{0: resource, 1: int} the child's socket and process id */
    private static function child(string $level, Closure $work): array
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
            $result = self::answerOf(fn (): mixed => DB::transaction($work));
        } finally {
            fwrite($pair[1], json_encode($result, JSON_THROW_ON_ERROR));
            fflush($pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1); // not reached
    }

    /** @return array{value: mixed, error: string|null} the value, or the refusal in one word */
    private static function answerOf(Closure $work): array
    {
        try {
            return ['value' => $work(), 'error' => null];
        } catch (StaleWrite) {
            return ['value' => null, 'error' => StaleWrite::CODE];
        } catch (DoctorProblem $e) {
            return ['value' => null, 'error' => $e->problem];
        } catch (ModelNotFoundException) {
            return ['value' => null, 'error' => 'not_found'];
        } catch (Throwable $e) {
            // A serialization failure inside a transaction arrives as a DeadlockException, a PDOException with the code 0: the
            // SQLSTATE stands in the driver's own error, the last one of the chain.
            $state = null;
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $state = $cause instanceof PDOException ? (string) $cause->getCode() : $state;
            }

            return ['value' => null, 'error' => $state ?? $e::class.': '.$e->getMessage()];
        }
    }

    /** An id of a doctor that the cleanup finds: the model's own is random on purpose. */
    public static function id(): string
    {
        return (string) Str::uuid7();
    }
}
