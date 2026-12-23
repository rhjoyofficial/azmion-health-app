<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Admin\Actions\DeleteCmsImage;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\ContentFixtures;
use Tests\Support\RaceTurn;
use Tests\Support\SettingsFixtures;

/*
 * The races of the small picture copies (plan-WP-10 decision 31), with real connections, real commits and the real storage,
 * at READ COMMITTED and REPEATABLE READ:
 *
 * - `cms:image-variants` against the delete of the same picture, in both orders: a deleted picture is never left with a copy.
 * - Two runs of `cms:image-variants` at once: one copy per width, and its object is still there (a second writer of the same
 *   key would fail on the unique key and then clear away the object of the first).
 *
 * The first one keeps its transaction open until the database says that another session waits for it, so a pass means that the
 * two really met. A file of public-media has a random id, so the rows are removed by id here and not by CommittedChild's marker.
 */

const WP10_IMAGES_RACE_CHILD = 'wp10_images_race_child';

/** Keeps the transaction open until another session waits for one of its locks. */
function wp10ImagesRaceUntilMet(): void
{
    $deadline = hrtime(true) + 30_000_000_000;
    do {
        // pg_locks is read anew inside a transaction; pg_stat_activity would be a snapshot.
        $waiting = DB::selectOne('SELECT count(*) AS n FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY (pg_blocking_pids(pid))');
        if ((int) $waiting->n > 0) {
            usleep(100_000);

            return;
        }
        usleep(5_000);
    } while (hrtime(true) < $deadline);

    throw new RuntimeException('nobody waited for the first one');
}

/**
 * Runs $work in forked children at once, each on its own connection at $isolation, and gives what each answered.
 *
 * @param  array<string, Closure(): mixed>  $work
 * @return array<string, mixed>
 */
function wp10ImagesRaceParallel(string $isolation, array $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.WP10_IMAGES_RACE_CHILD => $config]);
    DB::purge(WP10_IMAGES_RACE_CHILD);

    $children = [];
    foreach ($work as $label => $run) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $pid = $pair === false ? -1 : pcntl_fork();
        if ($pair === false || $pid === -1) {
            throw new RuntimeException('wp10ImagesRaceParallel: no child');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            wp10ImagesRaceChild($pair[1], $run);
        }
        fclose($pair[1]);
        $children[$label] = [$pid, $pair[0]];
    }

    $answers = [];
    foreach ($children as $label => [$pid, $socket]) {
        $answers[$label] = json_decode((string) stream_get_contents($socket), true);
        fclose($socket);
        pcntl_waitpid($pid, $status);
    }

    return $answers;
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function wp10ImagesRaceChild(mixed $socket, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $answer = 'error: no result';
    try {
        DB::setDefaultConnection(WP10_IMAGES_RACE_CHILD);
        DB::statement("SET lock_timeout = '40s'");
        $answer = $run();
    } catch (Throwable $e) {
        $answer = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
    } finally {
        fwrite($socket, (string) json_encode($answer));
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/** Runs $work in a transaction, tells the others that it has written, and commits once one of them waits. */
function wp10ImagesRaceFirst(string $turn, Closure $work): mixed
{
    return DB::transaction(function () use ($turn, $work): mixed {
        $answer = $work();
        RaceTurn::signal($turn);
        wp10ImagesRaceUntilMet();

        return $answer;
    });
}

/**
 * A committed picture of 1000 x 500 without copies, and the two settings the maker reads; $race gets its id. Afterwards
 * everything is removed again: the objects, the rows of files by id and key, the rest by the marker.
 */
function wp10ImagesRace(Closure $race): void
{
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-wp10-images-race-'.bin2hex(random_bytes(4)));
    $turns = [RaceTurn::path(), RaceTurn::path()];
    $id = null;
    try {
        $id = (string) CommittedChild::run($cacheDir, function (): array {
            SettingsFixtures::definition('site.image_widths', ['type' => 'int_list', 'default_value' => '[480, 960]', 'max_value' => '4', 'allowed' => '{"item_min": 160, "item_max": 1920}']);
            SettingsFixtures::definition('low_data.image_max_kb', ['default_value' => '150']);

            return ['id' => app(FileStore::class)->storeGenerated(ObjectPath::cmsImage(), ContentFixtures::png(1000, 500), 'image/png')->id];
        })['id'];

        $race($id, ...$turns);
    } finally {
        array_map(RaceTurn::cleanUp(...), $turns);
        ContentFixtures::removeObjects();
        if ($id !== null) {
            CommittedChild::rawChange('DELETE FROM files WHERE id = ?::uuid OR object_key LIKE ?', [$id, "cms-variants/{$id}/%"]);
        }
        CommittedChild::cleanUp($marker, $cacheDir, ['site.image_widths', 'low_data.image_max_kb']);
    }
}

/** @return list<string> the keys of the copies of one picture that are not marked deleted */
function wp10ImagesRaceLive(string $id): array
{
    return DB::table('files')->where('object_key', 'like', "cms-variants/{$id}/%")->whereNull('deleted_at')->orderBy('object_key')->pluck('object_key')->all();
}

it('leaves no copy behind when the picture is deleted while the command makes its copies', function (string $isolation): void {
    wp10ImagesRace(function (string $id, string $written) use ($isolation): void {
        $answers = wp10ImagesRaceParallel($isolation, [
            'make' => fn (): mixed => wp10ImagesRaceFirst($written, fn (): int => app(CmsImageCopies::class)->make($id)),
            'delete' => function () use ($id, $written): string {
                RaceTurn::await($written, 60_000);
                app(DeleteCmsImage::class)->handle($id, 'Race delete');

                return 'deleted';
            },
        ]);

        expect($answers)->toBe(['make' => 2, 'delete' => 'deleted'])
            ->and(DB::table('files')->where('id', $id)->whereNotNull('deleted_at')->exists())->toBeTrue()
            ->and(DB::table('files')->where('object_key', 'like', "cms-variants/{$id}/%")->count())->toBe(2)
            ->and(wp10ImagesRaceLive($id))->toBe([]);
    });
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('stores no copy of a picture that was deleted while its copies were drawn', function (string $isolation): void {
    wp10ImagesRace(function (string $id, string $drawn, string $deleted) use ($isolation): void {
        $answers = wp10ImagesRaceParallel($isolation, [
            'delete' => function () use ($id, $drawn, $deleted): mixed {
                RaceTurn::await($drawn, 60_000);

                return wp10ImagesRaceFirst($deleted, function () use ($id): string {
                    app(DeleteCmsImage::class)->handle($id, 'Race delete');

                    return 'deleted';
                });
            },
            'store' => function () use ($id, $drawn, $deleted): int {
                $copies = app(CmsImageCopies::class);
                $ready = $copies->draw((new ImageReencoder)->reencode(ContentFixtures::png(1000, 500), new ImageLimits));
                RaceTurn::signal($drawn);
                RaceTurn::await($deleted, 60_000);

                return $copies->store($id, $ready);
            },
        ]);

        expect($answers)->toBe(['delete' => 'deleted', 'store' => 0])
            ->and(DB::table('files')->where('object_key', 'like', "cms-variants/{$id}/%")->count())->toBe(0);
    });
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('makes each copy once when two runs of the command meet, and its object stays readable', function (string $isolation): void {
    wp10ImagesRace(function (string $id, string $written) use ($isolation): void {
        $answers = wp10ImagesRaceParallel($isolation, [
            'first' => fn (): mixed => wp10ImagesRaceFirst($written, fn (): int => app(CmsImageCopies::class)->make($id)),
            'second' => function () use ($id, $written): int {
                RaceTurn::await($written, 60_000);

                return app(CmsImageCopies::class)->make($id);
            },
        ]);

        expect($answers)->toBe(['first' => 2, 'second' => 0])
            ->and(wp10ImagesRaceLive($id))->toBe(["cms-variants/{$id}/w480", "cms-variants/{$id}/w960"]);
        foreach ([480, 960] as $width) {
            $copy = StoredFile::query()->where('object_key', "cms-variants/{$id}/w{$width}")->firstOrFail();
            expect(getimagesizefromstring(app(FileStore::class)->read($copy))[0] ?? null)->toBe($width);
        }
    });
})->with(['READ COMMITTED', 'REPEATABLE READ']);
