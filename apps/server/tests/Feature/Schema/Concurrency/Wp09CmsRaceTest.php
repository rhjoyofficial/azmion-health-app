<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Admin\Actions\CmsRefused;
use App\Modules\Admin\Actions\DeleteCmsImage;
use App\Modules\Admin\Actions\PublishCmsVersion;
use App\Modules\Admin\Actions\SaveCmsDraft;
use App\Modules\Admin\Actions\SetCmsEntryOrder;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CmsFixtures;
use Tests\Support\CommittedChild;
use Tests\Support\ContentFixtures;

/*
 * The CMS races of plan-WP-09 (decisions 40, 42a and 44), real connections and real commits, at READ COMMITTED and
 * REPEATABLE READ; the house pattern of Wp09ContentRaceTest (forked children on their own connections, a barrier,
 * SIGKILL at the end). Committed fixtures are made in a CommittedChild and removed by cleanUp().
 *
 * - Two saves of the same next version of one entry: the UNIQUE (entry_id, version) lets exactly one through, the other
 *   is stale_write (the database holds the rule, decision 40).
 * - A publish of a version that names a picture against the delete of that picture, in both orders: exactly one passes,
 *   the other is refused (image_in_use or image_deleted); a published version never names a deleted picture.
 * - Two order saves of one slug, one from the bn row and one from the en row: the language rows are locked in id order
 *   first, so they wait for each other (no deadlock); exactly one passes, the other is stale_write.
 *
 * Every helper here is prefixed wp09CmsRace (one global namespace for all Pest files).
 */

const WP09_CMS_RACE_CHILD = 'wp09_cms_race_child';

function wp09CmsRaceConnection(string $name, ?string $isolation = null): void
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
function wp09CmsRaceParallel(string $isolation, string $userId, array $work): array
{
    wp09CmsRaceConnection(WP09_CMS_RACE_CHILD, $isolation);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('wp09CmsRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('wp09CmsRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp09CmsRaceChild($pair[1], (string) $label, $userId, $run);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('wp09CmsRaceParallel: a child did not get ready');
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
function wp09CmsRaceChild(mixed $socket, string $label, string $userId, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = "{$label} error: no result";
    try {
        DB::setDefaultConnection(WP09_CMS_RACE_CHILD);
        DB::connection(WP09_CMS_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        Auth::setUser(User::query()->findOrFail($userId));
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $run();
            $result = "{$label} ok";
        } catch (StaleWrite) {
            $result = "{$label} stale_write";
        } catch (CmsRefused|ValidationException) {
            $result = "{$label} refused";
        } catch (QueryException $e) {
            $result = "{$label} error: ".$e->getCode().' '.str_replace("\n", ' ', $e->getMessage());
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
 * Commits a staff user, the bn and en entries of one service slug (version 1 each), a picture row under cms/images/{id}
 * and, on the en entry, a version 2 that names the picture; warms the paths.
 *
 * @return array{user: string, bn: string, en: string, file: string, imageVersion: string}
 */
function wp09CmsRaceFixtures(string $cacheDir): array
{
    /** @var array{user: string, bn: string, en: string, file: string, imageVersion: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        $user = User::factory()->kind('staff')->create();
        $bn = CmsEntry::factory()->create(['kind' => 'service', 'slug' => 'race-'.bin2hex(random_bytes(4)), 'locale' => 'bn']);
        $en = CmsEntry::factory()->create(['kind' => 'service', 'slug' => $bn->slug, 'locale' => 'en']);
        foreach ([$bn, $en] as $entry) {
            CmsEntryVersion::factory()->create(['entry_id' => $entry->id, 'version' => 1, 'blocks' => [CmsFixtures::paragraph()], 'edited_by' => $user->id]);
        }
        $file = ContentFixtures::fileRow('cms/images/{id}');
        $imageVersion = CmsEntryVersion::factory()->create([
            'entry_id' => $en->id, 'version' => 2, 'blocks' => [CmsFixtures::imageBlock($file)], 'edited_by' => $user->id,
        ]);

        return ['user' => (string) $user->id, 'bn' => (string) $bn->id, 'en' => (string) $en->id, 'file' => $file, 'imageVersion' => (string) $imageVersion->id];
    });

    // One rolled-back pass of each path loads its classes before the children fork (a cold child is slow to start).
    Auth::setUser(User::query()->findOrFail($ids['user']));
    try {
        DB::transaction(function () use ($ids): never {
            app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('Warm'), $ids['user']);
            app(SetCmsEntryOrder::class)->handle($ids['bn'], 1, (string) ETag::of('cms_entries', $ids['bn']));

            throw new RuntimeException('wp09CmsRaceFixtures warm-up');
        });
    } catch (RuntimeException $e) {
        if ($e->getMessage() !== 'wp09CmsRaceFixtures warm-up') {
            throw $e;
        }
    }
    Auth::forgetUser();

    return $ids;
}

/** @return array{title: string, summary: null, blocks: list<array<string, mixed>>, seo: array{title: null, description: null}} */
function wp09CmsRaceDraft(string $title): array
{
    return ['title' => $title, 'summary' => null, 'blocks' => [CmsFixtures::paragraph($title)], 'seo' => ['title' => null, 'description' => null]];
}

function wp09CmsRaceCheck(): Connection
{
    wp09CmsRaceConnection('wp09_cms_race_check');

    return DB::connection('wp09_cms_race_check');
}

it('lets exactly one of two saves of the same next version through; the other is stale_write', function (string $isolation): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09CmsRaceFixtures($cacheDir);

        $results = wp09CmsRaceParallel($isolation, $ids['user'], [
            'first' => fn () => app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('First'), $ids['user']),
            'second' => fn () => app(SaveCmsDraft::class)->handle($ids['bn'], 1, wp09CmsRaceDraft('Second'), $ids['user']),
        ]);

        $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
        sort($outcomes);
        $check = wp09CmsRaceCheck();
        $versions = $check->table('cms_entry_versions')->where('entry_id', $ids['bn'])->orderBy('version')->pluck('version')->all();
        $audits = $check->table('audit_logs')->where('subject_id', $ids['bn'])->where('action', 'cms.version_saved')->count();
        DB::purge('wp09_cms_race_check');

        expect($outcomes)->toBe(['ok', 'stale_write'])
            ->and($versions)->toBe([1, 2])
            ->and($audits)->toBe(1);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('never lets a publish naming a picture and the delete of that picture both pass', function (string $isolation, string $first): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09CmsRaceFixtures($cacheDir);

        // Whoever goes first holds its locks inside its transaction for a while; the other starts 150 ms later.
        $publish = fn (bool $hold) => DB::transaction(function () use ($ids, $hold): void {
            app(PublishCmsVersion::class)->handle($ids['en'], $ids['imageVersion']);
            if ($hold) {
                usleep(400_000);
            }
        }, 2);
        $delete = fn (bool $hold) => DB::transaction(function () use ($ids, $hold): void {
            app(DeleteCmsImage::class)->handle($ids['file'], 'Race delete');
            if ($hold) {
                usleep(400_000);
            }
        }, 2);

        $results = wp09CmsRaceParallel($isolation, $ids['user'], [
            'publish' => function () use ($publish, $first): void {
                if ($first !== 'publish') {
                    usleep(150_000);
                }
                $publish($first === 'publish');
            },
            'delete' => function () use ($delete, $first): void {
                if ($first !== 'delete') {
                    usleep(150_000);
                }
                $delete($first === 'delete');
            },
        ]);

        $check = wp09CmsRaceCheck();
        $published = $check->table('cms_entries')->where('id', $ids['en'])->value('published_version_id');
        $deleted = $check->table('files')->where('id', $ids['file'])->value('deleted_at');
        DB::purge('wp09_cms_race_check');

        $expected = $first === 'publish' ? ['delete refused', 'publish ok'] : ['delete ok', 'publish refused'];
        expect($results)->toBe($expected)
            ->and($published !== null && $deleted !== null)->toBeFalse();
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['publish', 'delete']);

it('lets two order saves from the bn and the en row wait for each other: one passes, one is stale_write, no deadlock', function (string $isolation): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp09-cms-race-'.bin2hex(random_bytes(4)));

    try {
        $ids = wp09CmsRaceFixtures($cacheDir);
        $bnPage = (string) ETag::of('cms_entries', $ids['bn']);
        $enPage = (string) ETag::of('cms_entries', $ids['en']);

        $results = wp09CmsRaceParallel($isolation, $ids['user'], [
            'bn' => fn () => app(SetCmsEntryOrder::class)->handle($ids['bn'], 10, $bnPage),
            'en' => fn () => app(SetCmsEntryOrder::class)->handle($ids['en'], 20, $enPage),
        ]);

        $outcomes = array_map(fn (string $r): string => explode(' ', $r, 2)[1], $results);
        sort($outcomes);
        $check = wp09CmsRaceCheck();
        $sorts = $check->table('cms_entries')->whereIn('id', [$ids['bn'], $ids['en']])->pluck('sort')->unique()->values()->all();
        DB::purge('wp09_cms_race_check');

        expect($outcomes)->toBe(['ok', 'stale_write'])
            ->and($sorts)->toHaveCount(1)
            ->and($sorts[0])->toBeIn([10, 20]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);
