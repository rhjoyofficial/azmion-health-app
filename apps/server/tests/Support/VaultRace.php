<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Auth\Contracts\StepUpGate;
use App\Core\Crypto\BlindIndex;
use App\Core\Http\StaleWrite;
use App\Core\Time\TestClock;
use App\Models\User;
use App\Modules\Accounts\Models\Person;
use App\Modules\Vault\Support\VaultProblem;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Two forked children with real commits, each on its own connection, for the races of the vault (the harness of
 * AccountsD2RaceTest as a class). The first keeps its transaction open until the second waits for it: a pair that never
 * meets is an error, so no case passes with one side simply after the other. Every row made has a UUIDv7 key after the
 * marker, or is a file of such a person, and is removed at the end.
 */
final class VaultRace
{
    public const array LEVELS = ['READ COMMITTED', 'REPEATABLE READ'];

    private const string CHILD = 'vault_race_child';

    private const string PARENT = 'vault_race_parent';

    private string $marker;

    private readonly PDO $pdo;

    private bool $seeded = false;

    public function __construct()
    {
        // The marker first, from the real clock, then the clock at the next whole second: ids the frozen clock makes sort after it.
        $this->marker = (string) Str::uuid7();
        TestClock::install(CarbonImmutable::now('UTC')->addSecond()->startOfSecond()->format('Y-m-d H:i:s'));
        config(['database.connections.'.self::PARENT => config('database.connections.'.config('database.default'))]);
        DB::purge(self::PARENT);
        $this->pdo = DB::connection(self::PARENT)->getPdo();
        if ((int) $this->value('SELECT count(*) FROM setting_definitions') === 0) {
            $this->seeded = true;
            $this->committed(fn () => (new SettingDefinitionSeeder)->run());
        }
    }

    /** @template T @param Closure(): T $make @return T */
    public function committed(Closure $make): mixed
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(self::PARENT);
        try {
            return DB::connection(self::PARENT)->transaction($make);
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    /** @param list<mixed> $values */
    public function value(string $sql, array $values = []): mixed
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($values);

        return $statement->fetchColumn();
    }

    /** A committed patient login with their own person. @return array{0: User, 1: Person} */
    public function patient(): array
    {
        return $this->committed(function (): array {
            $phone = '+88017'.random_int(10000000, 99999999);
            $user = User::factory()->create(['phone_enc' => $phone, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $phone)]);

            return [$user, Person::factory()->create(['user_id' => $user->id])];
        });
    }

    /**
     * $first runs in a transaction that stays open until $second waits for it. Both may retry as the code itself does.
     *
     * @return list<string> what each answered: 'ok', the code of a refusal, 'not_found' or 'error: ...'
     */
    public function overlap(string $isolation, Closure $first, Closure $second): array
    {
        $config = config('database.connections.'.config('database.default'));
        $config['isolation_level'] = strtolower($isolation);
        config(['database.connections.'.self::CHILD => $config]);
        [$turn, $over] = [RaceTurn::path(), RaceTurn::path()];
        try {
            return $this->fork([
                fn () => DB::transaction(function () use ($first, $turn, $over): void {
                    $first();
                    RaceTurn::signal($turn);
                    self::waitUntilSomebodyWaits($over);
                }),
                function () use ($second, $turn, $over): void {
                    RaceTurn::await($turn, 30_000);
                    try {
                        $second();
                    } finally {
                        RaceTurn::signal($over);
                    }
                },
            ]);
        } finally {
            RaceTurn::cleanUp($turn);
            RaceTurn::cleanUp($over);
        }
    }

    public function cleanUp(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->exec('SET session_replication_role = replica');
        // A file made to look old has a key from before the marker: it is found by its person.
        $this->pdo->prepare('DELETE FROM files WHERE owner_person_id >= ?::uuid')->execute([$this->marker]);
        $tables = $this->pdo->query("SELECT c.relname FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.atttypid = 'uuid'::regtype
            WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p') AND NOT c.relispartition")->fetchAll(PDO::FETCH_COLUMN);
        RaceDoctors::delete($this->pdo, $this->marker);
        foreach ($tables as $table) {
            $this->pdo->prepare("DELETE FROM \"{$table}\" WHERE id >= ?::uuid")->execute([$this->marker]);
        }
        if ($this->seeded) {
            $this->pdo->exec('DELETE FROM setting_definitions');
        }
        $this->pdo->exec('SET session_replication_role = DEFAULT');
        DB::purge(self::PARENT);
    }

    private static function waitUntilSomebodyWaits(string $over): void
    {
        $deadline = hrtime(true) + 60_000_000_000;
        while (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid)))')) {
            clearstatcache(true, $over);
            if (is_file($over) || hrtime(true) > $deadline) {
                throw new RuntimeException('VaultRace: the second side did not wait for the first, the two never met');
            }
            usleep(10_000);
        }
    }

    /** @param list<Closure> $works @return list<string> */
    private function fork(array $works): array
    {
        $children = [];
        foreach ($works as $work) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = $pair === false ? -1 : pcntl_fork();
            if ($pair === false || $pid === -1) {
                throw new RuntimeException('VaultRace: no child');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                self::child($pair[1], $work);
            }
            fclose($pair[1]);
            $children[$pid] = $pair[0];
        }
        $results = [];
        foreach ($children as $pid => $socket) {
            $results[] = trim((string) stream_get_contents($socket));
            fclose($socket);
            pcntl_waitpid($pid, $status);
        }

        return $results;
    }

    /** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
    private static function child(mixed $socket, Closure $work): never
    {
        $inherited = [];
        foreach (DB::getConnections() as $connection) {
            $inherited[] = $connection->getRawPdo();
            $inherited[] = $connection->getRawReadPdo();
        }
        $result = 'error: no result';
        try {
            DB::setDefaultConnection(self::CHILD);
            DB::connection(self::CHILD)->statement("SET lock_timeout = '20s'");
            app()->forgetScopedInstances();
            // Who may act has its own tests: a fresh step-up in every child.
            app()->instance(StepUpGate::class, new class implements StepUpGate
            {
                public function isFresh(): bool
                {
                    return true;
                }
            });
            try {
                $work();
                $result = 'ok';
            } catch (VaultProblem $problem) {
                $result = $problem->problem;
            } catch (StaleWrite) {
                $result = 'stale_write';
            } catch (NotFoundHttpException) {
                $result = 'not_found';
            }
        } catch (Throwable $e) {
            $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage()).' at '.$e->getFile().':'.$e->getLine();
        } finally {
            fwrite($socket, $result);
            fflush($socket);
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1); // not reached
    }
}
