<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingChangedMeanwhile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Models\Area;
use App\Modules\Foundation\Models\Role;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\SettingsFixtures;

/*
 * The settings races of plan-WP-09 (decisions 4, 5b and 6), with real connections and real commits, at READ
 * COMMITTED and REPEATABLE READ. The house pattern of StaleWriteRaceTest: forked children (pcntl), each on its OWN
 * connection, a barrier, SIGKILL at the end so no destructor closes the parent's session. Committed fixtures are made
 * in a CommittedChild and removed by CommittedChild::cleanUp() (every row from the marker on, and the definition).
 *
 * - Two saves from the same page (same expected version): exactly one passes, the other is the stale_write, on a
 *   level that holds a row and on one that holds none yet.
 * - An area or a custom role deleted while an override naming it is saved: whichever commits first wins, the other is
 *   refused (the no-op UPDATE lock of settings_scope_target_guard and the delete guard), in both orders.
 * - A REPEATABLE READ reader whose snapshot is older than a committed write never stores the old value under the new
 *   cache token (decision 5b).
 *
 * Every helper here is prefixed wp09Settings (one global namespace for all Pest files).
 */

const WP09_SETTINGS_RACE_KEY = 'test.wp09_race';
const WP09_SETTINGS_RACE_CHILD = 'wp09_settings_race_child';

/** Another connection of the test database, at $isolation when given. */
function wp09SettingsConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/**
 * Runs $work in two forked children at once, each on its own connection at $isolation, and gives what each ended
 * with, sorted: "<label> ok", "<label> stale_write", "<label> refused" or "<label> error: ...".
 *
 * @param  array<string, Closure(): mixed>  $work  label => what that child does
 * @return list<string>
 */
function wp09SettingsParallel(string $isolation, array $work): array
{
    wp09SettingsConnection(WP09_SETTINGS_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09SettingsParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09SettingsParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09SettingsChild($pair[1], (string) $label, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09SettingsParallel: a child did not get ready');
        }
    }
    foreach ($children as $socket) {
        fwrite($socket, 'g');
    }

    $results = [];
    foreach ($children as $pid => $socket) {
        $results[] = trim((string) stream_get_contents($socket));
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }
    sort($results);

    return $results;
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function wp09SettingsChild(mixed $socket, string $label, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_SETTINGS_RACE_CHILD);
        DB::connection(WP09_SETTINGS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (SettingChangedMeanwhile) {
            $result = "{$label} stale_write";
        } catch (InvalidSettingValue) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
            // The guards answer with their own SQLSTATE: 23503 (the target is gone), 23001 (the target is in use).
            $result = in_array($e->getCode(), ['23503', '23001'], true) ? "{$label} refused" : "{$label} error: ".$e->getMessage();
        } catch (Throwable $e) {
            $result = "{$label} error: ".$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = "{$label} error: setup: ".$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Commits the race definition, one global value (version 1) and the targets, and gives the target ids.
 *
 * @return array{area: string, role: string}
 */
function wp09SettingsFixtures(string $cacheDir): array
{
    /** @var array{area: string, role: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        SettingsFixtures::definition(WP09_SETTINGS_RACE_KEY);
        app()->build(SettingsService::class)->asSystem()->set(WP09_SETTINGS_RACE_KEY, 20, SettingScope::global(), 'Race fixture');

        return [
            'area' => (string) Area::factory()->create()->getKey(),
            'role' => (string) Role::factory()->create()->getKey(),
        ];
    });

    // One save rolled back in this process loads every class of the save path before the children fork: a cold
    // child autoloading from the bind mount took about 200 ms to reach its insert, longer than the 150 ms head start.
    try {
        DB::transaction(function (): never {
            wp09SettingsSave(SettingScope::global(), 21);

            throw new RuntimeException('wp09SettingsFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09SettingsFixtures warm-up') {
            throw $e;
        }
    }

    return $ids;
}

function wp09SettingsSave(SettingScope $scope, int $value, ?int $expectedVersion = null): void
{
    app()->build(SettingsService::class)->asSystem()
        ->set(WP09_SETTINGS_RACE_KEY, $value, $scope, 'Race save', expectedVersion: $expectedVersion);
}

it('lets exactly one of two saves from the same page through, on a level with a row and on one without', function (string $isolation, string $level): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09SettingsFixtures($cacheDir);
        // Global holds version 1; the area level holds nothing yet (version 0).
        [$scope, $page] = $level === 'global' ? [SettingScope::global(), 1] : [SettingScope::area($ids['area']), 0];

        $results = wp09SettingsParallel($isolation, [
            'first' => fn () => wp09SettingsSave($scope, 31, $page),
            'second' => fn () => wp09SettingsSave($scope, 32, $page),
        ]);

        [$scopeType, $scopeId] = $scope->target();
        wp09SettingsConnection('wp09_settings_check');
        $versions = DB::connection('wp09_settings_check')->table('setting_changes')->where('key', WP09_SETTINGS_RACE_KEY)
            ->where('scope_type', $scopeType->value)->where('scope_id', $scopeId)->pluck('version')->all();
        DB::purge('wp09_settings_check');

        // Either child may win: compare the outcomes without their labels.
        $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
        sort($outcomes);

        expect($outcomes)->toBe(['ok', 'stale_write'])
            ->and($versions)->toEqualCanonicalizing($level === 'global' ? [1, 2] : [1]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['global', 'area']);

it('refuses the override of a target deleted first, and the delete of a target an override took first', function (string $isolation, string $target, string $first): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09SettingsFixtures($cacheDir);
        $id = $ids[$target];
        $scope = $target === 'area' ? SettingScope::area($id) : SettingScope::role($id);
        $table = $target === 'area' ? 'areas' : 'roles';

        // Whoever goes first holds its locks for a while inside its transaction; the other starts 150 ms later.
        $hold = fn (Closure $step): mixed => DB::transaction(function () use ($step): void {
            $step();
            usleep(400_000);
        }, 2);
        $late = function (Closure $step): void {
            usleep(150_000);
            DB::transaction($step, 2);
        };
        $delete = fn () => DB::table($table)->where('id', $id)->delete();
        $save = fn () => wp09SettingsSave($scope, 44);

        $results = wp09SettingsParallel($isolation, $first === 'delete'
            ? ['delete' => fn () => $hold($delete), 'save' => fn () => $late($save)]
            : ['delete' => fn () => $late($delete), 'save' => fn () => $hold($save)]);

        wp09SettingsConnection('wp09_settings_check');
        $exists = DB::connection('wp09_settings_check')->table($table)->where('id', $id)->exists();
        $overrides = DB::connection('wp09_settings_check')->table('settings')->where('key', WP09_SETTINGS_RACE_KEY)
            ->where('scope_id', $id)->count();
        DB::purge('wp09_settings_check');

        expect($results)->toBe($first === 'delete' ? ['delete ok', 'save refused'] : ['delete refused', 'save ok'])
            ->and([$exists, $overrides])->toBe($first === 'delete' ? [false, 0] : [true, 1]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['area', 'role'])->with(['delete', 'save']);

it('never stores the value a reader in a transaction saw under the token of a write committed meanwhile (decision 5b)', function (string $isolation): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-settings-race-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function () use ($isolation): array {
            $key = WP09_SETTINGS_RACE_KEY;
            SettingsFixtures::definition($key);
            wp09SettingsConnection('wp09_settings_reader', $isolation);
            wp09SettingsConnection('wp09_settings_writer');
            $reader = app()->build(SettingsService::class);
            $writer = app()->build(SettingsService::class)->asSystem();

            // A warm entry under the first token, read outside any transaction.
            $warm = $reader->int($key);

            // The reader's transaction takes its snapshot now, before the writer commits.
            DB::setDefaultConnection('wp09_settings_reader');
            DB::beginTransaction();
            DB::select('SELECT count(*) FROM setting_changes');

            DB::setDefaultConnection('wp09_settings_writer');
            $writer->set($key, 30, SettingScope::global(), 'Committed while the reader is open');

            DB::setDefaultConnection('wp09_settings_reader');
            $inside = $reader->int($key);
            DB::commit();

            DB::setDefaultConnection(CommittedChild::CONNECTION);

            return [
                'warm' => $warm,
                'inside_old_snapshot' => $inside,
                'after' => $reader->int($key),
                'after_other_request' => app()->build(SettingsService::class)->int($key),
            ];
        });

        // REPEATABLE READ still sees its old snapshot inside; READ COMMITTED sees the commit at its next statement.
        $inside = $isolation === 'REPEATABLE READ' ? 15 : 30;
        expect($seen)->toBe(['warm' => 15, 'inside_old_snapshot' => $inside, 'after' => 30, 'after_other_request' => 30]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_SETTINGS_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);
