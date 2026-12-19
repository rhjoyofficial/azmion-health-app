<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Admin\Actions\AreaInUse;
use App\Modules\Admin\Actions\DeleteArea;
use App\Modules\Admin\Actions\SetCoverage;
use App\Modules\Admin\Actions\UpdateArea;
use App\Modules\Admin\Models\Area;
use App\Modules\Services\Models\Partner;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\SettingsFixtures;

/*
 * The area races of plan-WP-09 (decisions 6, 22, 23 and 53), real connections and real commits, at READ COMMITTED
 * and REPEATABLE READ; the house pattern of Wp09SettingsRaceTest (forked children on their own connections, a
 * barrier, SIGKILL at the end). Committed fixtures are made in a CommittedChild and removed by cleanUp().
 *
 * - Two coverage saves, or two renames, of one area from the same page: exactly one passes, the other is stale_write.
 * - A coverage save against a partner write naming that upazila (partners_guard locks the upazila with a no-op
 *   UPDATE): the save waits or fails to serialise, retries once and passes; both commit.
 * - DeleteArea against an override of that area: whichever commits first wins, the other is refused (area_in_use, or
 *   the scope-target guard), in both orders.
 *
 * Every helper here is prefixed wp09Content (one global namespace for all Pest files).
 */

const WP09_CONTENT_RACE_KEY = 'test.wp09_content_race';
const WP09_CONTENT_RACE_CHILD = 'wp09_content_race_child';

function wp09ContentConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/**
 * Runs $work in forked children at once, each on its own connection at $isolation, signed in as $userId, and gives
 * what each ended with, sorted: "<label> ok", "<label> stale_write", "<label> refused" or "<label> error: ...".
 *
 * @param  array<string, Closure(): mixed>  $work
 * @return list<string>
 */
function wp09ContentParallel(string $isolation, string $userId, array $work): array
{
    wp09ContentConnection(WP09_CONTENT_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09ContentParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09ContentParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09ContentChild($pair[1], (string) $label, $userId, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09ContentParallel: a child did not get ready');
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
function wp09ContentChild(mixed $socket, string $label, string $userId, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_CONTENT_RACE_CHILD);
        DB::connection(WP09_CONTENT_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        Auth::setUser(User::query()->findOrFail($userId));
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (StaleWrite) {
            $result = "{$label} stale_write";
        } catch (AreaInUse|InvalidSettingValue) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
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
 * Commits a district with one covered upazila, a staff user and the race definition; warms the save paths.
 *
 * @return array{district: string, upazila: string, user: string}
 */
function wp09ContentFixtures(string $cacheDir): array
{
    /** @var array{district: string, upazila: string, user: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        SettingsFixtures::definition(WP09_CONTENT_RACE_KEY);
        $district = Area::factory()->level('district')->create(['in_coverage' => true]);
        $upazila = Area::factory()->level('upazila')->create(['parent_id' => $district->id, 'in_coverage' => true]);

        return [
            'district' => (string) $district->id,
            'upazila' => (string) $upazila->id,
            'user' => (string) User::factory()->kind('staff')->create()->getKey(),
        ];
    });

    // One rolled-back pass of each path loads its classes before the children fork (a cold child is slow to start).
    Auth::setUser(User::query()->findOrFail($ids['user']));
    try {
        DB::transaction(function () use ($ids): never {
            app(UpdateArea::class)->handle($ids['upazila'], ['name_bn' => 'ক', 'name_en' => 'Warm', 'sort' => 1], (string) ETag::of('areas', $ids['upazila']), 'Warm-up');
            app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => false, 'version' => (string) ETag::of('areas', $ids['upazila'])]], 'Warm-up');
            app(SettingsService::class)->asSystem()->set(WP09_CONTENT_RACE_KEY, 3, SettingScope::area($ids['upazila']), 'Warm-up');

            throw new RuntimeException('wp09ContentFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09ContentFixtures warm-up') {
            throw $e;
        }
    }
    Auth::forgetUser();

    return $ids;
}

function wp09ContentCheck(): Connection
{
    wp09ContentConnection('wp09_content_check');

    return DB::connection('wp09_content_check');
}

it('lets exactly one of two coverage saves, or two renames, of one area from the same page through', function (string $isolation, string $what): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09ContentFixtures($cacheDir);
        $page = (string) ETag::of('areas', $ids['upazila']);
        $save = $what === 'coverage'
            ? fn (bool $on) => app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => $on, 'version' => $page]], 'Race')
            : fn (bool $on) => app(UpdateArea::class)->handle($ids['upazila'], ['name_bn' => 'নাম', 'name_en' => $on ? 'On' : 'Off', 'sort' => 1], $page, 'Race');

        $results = wp09ContentParallel($isolation, $ids['user'], [
            'first' => fn () => $save(false),
            'second' => fn () => $save(false),
        ]);

        $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
        sort($outcomes);
        $audits = wp09ContentCheck()->table('audit_logs')->where('subject_id', $ids['upazila'])->count();
        DB::purge('wp09_content_check');

        expect($outcomes)->toBe(['ok', 'stale_write'])
            ->and($audits)->toBe(1);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['coverage', 'rename']);

it('lets a coverage save wait for, or retry after, a partner write naming that upazila; both commit', function (string $isolation): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09ContentFixtures($cacheDir);

        $results = wp09ContentParallel($isolation, $ids['user'], [
            'partner' => fn () => DB::transaction(function () use ($ids): void {
                Partner::factory()->create(['areas_served' => [$ids['upazila']]]);
                usleep(400_000);
            }),
            'coverage' => function () use ($ids): void {
                usleep(150_000);
                app(SetCoverage::class)->handle([['area_id' => $ids['upazila'], 'in_coverage' => false, 'version' => (string) ETag::of('areas', $ids['upazila'])]], 'Race');
            },
        ]);

        $check = wp09ContentCheck();
        $state = [
            (bool) $check->table('areas')->where('id', $ids['upazila'])->value('in_coverage'),
            (bool) $check->table('areas')->where('id', $ids['district'])->value('in_coverage'),
            $check->table('partners')->whereRaw('areas_served @> ARRAY[?]::uuid[]', [$ids['upazila']])->count(),
        ];
        DB::purge('wp09_content_check');

        expect($results)->toBe(['coverage ok', 'partner ok'])
            ->and($state)->toBe([false, false, 1]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('refuses the override of an area DeleteArea removed first, and the delete of an area an override took first', function (string $isolation, string $first): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-content-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09ContentFixtures($cacheDir);
        $id = $ids['upazila'];

        // Whoever goes first holds its locks inside its transaction for a while; the other starts 150 ms later.
        $delete = fn (bool $hold) => DB::transaction(function () use ($id, $hold): void {
            app(DeleteArea::class)->handle($id, 'Race delete');
            if ($hold) {
                usleep(400_000);
            }
        }, 2);
        $save = fn (bool $hold) => DB::transaction(function () use ($id, $hold): void {
            app(SettingsService::class)->asSystem()->set(WP09_CONTENT_RACE_KEY, 44, SettingScope::area($id), 'Race save');
            if ($hold) {
                usleep(400_000);
            }
        }, 2);
        $late = function (Closure $step): void {
            usleep(150_000);
            $step(false);
        };

        $results = wp09ContentParallel($isolation, $ids['user'], $first === 'delete'
            ? ['delete' => fn () => $delete(true), 'save' => fn () => $late($save)]
            : ['delete' => fn () => $late($delete), 'save' => fn () => $save(true)]);

        $check = wp09ContentCheck();
        $state = [
            $check->table('areas')->where('id', $id)->exists(),
            $check->table('settings')->where('key', WP09_CONTENT_RACE_KEY)->where('scope_id', $id)->count(),
            $check->table('audit_logs')->where('action', 'area.deleted')->where('subject_id', $id)->count(),
        ];
        DB::purge('wp09_content_check');

        expect($results)->toBe($first === 'delete' ? ['delete ok', 'save refused'] : ['delete refused', 'save ok'])
            ->and($state)->toBe($first === 'delete' ? [false, 0, 1] : [true, 1, 0]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir, [WP09_CONTENT_RACE_KEY]);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['delete', 'save']);
