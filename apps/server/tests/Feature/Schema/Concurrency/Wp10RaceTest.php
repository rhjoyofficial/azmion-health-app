<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Admin\Actions\CmsRefused;
use App\Modules\Admin\Actions\DeleteCmsTopic;
use App\Modules\Admin\Actions\SaveCmsTopic;
use App\Modules\Admin\Actions\SetCmsEntryTopics;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsTopic;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CommittedChild;
use Tests\Support\RaceTurn;
use Tests\Support\SettingsFixtures;

/*
 * The races of the blog topics (plan-WP-10 decision 22a), with the real Actions, real connections and real commits, at
 * READ COMMITTED and REPEATABLE READ. The house pattern of Wp09RaceTest: forked children (pcntl), each on its OWN
 * connection, SIGKILL at the end so no destructor closes the parent's session; the fixtures are committed in a
 * CommittedChild and removed afterwards.
 *
 * The order is made by signals, never by a sleep: the first one writes inside an open transaction and signals
 * (RaceTurn); the second starts then; the first commits only once the database says that the second waits for it. That
 * the two met is part of every result.
 *
 * - Two saves of one post's topics, from the bn row and from the en row: one passes, the other is stale_write, and both
 *   language rows hold the winner's list. Guard: the lock and the new row version on every row of the slug.
 * - A topic deleted while a post takes it: whoever is first wins, the other gets the named refusal. Guard: the answer to
 *   the foreign key (23503 for the link, 23001 or 23503 for the delete).
 * - Two topics made with one slug: one passes, the other gets the words "taken" on the field. Guard: the answer to 23505.
 */

const WP10_RACE_CHILD = 'wp10_race_child';
const WP10_RACE_SETTING = 'site.post_topics_max';

function wp10RaceConnection(string $name, ?string $isolation = null): Connection
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);

    return DB::connection($name);
}

/**
 * Runs $first and $second in two forked children, each on its own connection at $isolation, signed in as $userId.
 * $first runs inside a transaction that stays open until $second waits for it. Gives "first <end>", "second <end>" and
 * whether they met; an end is ok, stale_write, the problem code of a CMS refusal, "field <name>" or "error: ...".
 *
 * @return array{first: string, second: string, met: bool}
 */
function wp10RaceRun(string $isolation, string $userId, Closure $first, Closure $second): array
{
    $turn = RaceTurn::path();
    $met = $turn.'-met';
    $work = [
        'first' => fn () => DB::transaction(function () use ($first, $turn, $met): void {
            $first();
            RaceTurn::signal($turn);
            $deadline = hrtime(true) + 8_000_000_000;
            while (hrtime(true) < $deadline) {
                if (DB::selectOne('SELECT count(*) AS waiting FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))')->waiting > 0) {
                    RaceTurn::signal($met);

                    return;
                }
                usleep(5_000);
            }
        }),
        'second' => function () use ($second, $turn): void {
            RaceTurn::await($turn);
            $second();
        },
    ];

    try {
        $config = config('database.connections.'.config('database.default'));
        $config['isolation_level'] = strtolower($isolation);
        config(['database.connections.'.WP10_RACE_CHILD => $config]);
        DB::purge(WP10_RACE_CHILD);

        $children = [];
        foreach ($work as $label => $run) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('wp10RaceRun: no socket pair');
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('wp10RaceRun: fork failed');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                wp10RaceChild($pair[1], $userId, $run);
            }
            fclose($pair[1]);
            $children[$label] = [$pid, $pair[0]];
        }

        $ends = [];
        foreach ($children as $label => [$pid, $socket]) {
            $ends[$label] = trim((string) stream_get_contents($socket));
            fclose($socket);
            pcntl_waitpid($pid, $status);
        }
        clearstatcache(true, $met);

        return ['first' => $ends['first'], 'second' => $ends['second'], 'met' => is_file($met)];
    } finally {
        RaceTurn::cleanUp($turn);
        RaceTurn::cleanUp($met);
    }
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function wp10RaceChild(mixed $socket, string $userId, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $end = 'error: no result';
    try {
        DB::setDefaultConnection(WP10_RACE_CHILD);
        DB::connection(WP10_RACE_CHILD)->statement("SET lock_timeout = '15s'");
        Auth::setUser(User::query()->findOrFail($userId));
        try {
            $run();
            $end = 'ok';
        } catch (StaleWrite) {
            $end = 'stale_write';
        } catch (CmsRefused $e) {
            $end = $e->problem;
        } catch (ValidationException $e) {
            $end = 'field '.implode(',', array_keys($e->errors()));
        } catch (QueryException $e) {
            $end = 'error: '.$e->getCode().' '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $end = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
    } finally {
        fwrite($socket, $end);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

/**
 * Commits a staff user, a post with its bn and en row, and the topics heart, child and diet (their slugs with a tail of
 * their own); then one rolled-back pass of each path loads its classes before the children fork.
 *
 * @return array{user: string, bn: string, en: string, heart: string, child: string, diet: string}
 */
function wp10RaceFixtures(string $cacheDir): array
{
    /** @var array{user: string, bn: string, en: string, heart: string, child: string, diet: string} $ids */
    $ids = CommittedChild::run($cacheDir, function (): array {
        SettingsFixtures::definition(WP10_RACE_SETTING, ['default_value' => '3', 'min_value' => '1', 'max_value' => '5']);
        $tail = bin2hex(random_bytes(4));
        $bn = CmsEntry::factory()->create(['kind' => 'post', 'slug' => "race-{$tail}", 'locale' => 'bn']);
        $made = [
            'user' => (string) User::factory()->kind('staff')->create()->id,
            'bn' => (string) $bn->id,
            'en' => (string) CmsEntry::factory()->create(['kind' => 'post', 'slug' => $bn->slug, 'locale' => 'en'])->id,
        ];
        foreach (['heart', 'child', 'diet'] as $slug) {
            $made[$slug] = (string) CmsTopic::factory()->create(['slug' => "{$slug}-{$tail}"])->id;
        }

        return $made;
    });

    Auth::setUser(User::query()->findOrFail($ids['user']));
    DB::beginTransaction();
    try {
        app(SetCmsEntryTopics::class)->handle($ids['bn'], [$ids['heart']], wp10RaceVersion('cms_entries', $ids['bn']));
        app(SaveCmsTopic::class)->create(wp10RaceTopic('race-warm-up'));
        app(DeleteCmsTopic::class)->handle($ids['diet'], wp10RaceVersion('cms_topics', $ids['diet']));
    } finally {
        DB::rollBack();
        Auth::forgetUser();
    }

    return $ids;
}

/** Links have no id of their own, so CommittedChild::cleanUp() cannot see them. */
function wp10RaceCleanUp(string $marker, string $cacheDir): void
{
    CommittedChild::rawChange('DELETE FROM cms_entry_topics WHERE entry_id >= ?::uuid', [$marker]);
    CommittedChild::cleanUp($marker, $cacheDir, [WP10_RACE_SETTING]);
}

function wp10RaceVersion(string $table, string $id): string
{
    return (string) ETag::of($table, $id);
}

/** @return array{slug: string, name_bn: string, name_en: string, sort: int} */
function wp10RaceTopic(string $slug, string $name = 'Race'): array
{
    return ['slug' => $slug, 'name_bn' => 'বিষয়', 'name_en' => $name, 'sort' => 1];
}

/**
 * What another connection sees when both are done: the topic ids of the two rows in order, and the links to a topic
 * that is not there.
 *
 * @param  array{bn: string, en: string}  $ids
 * @return array{bn: list<string>, en: list<string>, orphans: int}
 */
function wp10RaceLinks(array $ids): array
{
    $check = wp10RaceConnection('wp10_race_check');
    $of = fn (string $entry): array => $check->table('cms_entry_topics')->where('entry_id', $entry)->orderBy('position')->pluck('topic_id')->all();
    $links = [
        'bn' => $of($ids['bn']),
        'en' => $of($ids['en']),
        'orphans' => $check->table('cms_entry_topics as l')->leftJoin('cms_topics as t', 't.id', '=', 'l.topic_id')->whereNull('t.id')->count(),
    ];
    DB::purge('wp10_race_check');

    return $links;
}

beforeEach(function (): void {
    $this->marker = CommittedChild::marker();
    $this->cacheDir = storage_path('framework/cache/test-wp10-race-'.bin2hex(random_bytes(4)));
});

afterEach(function (): void {
    wp10RaceCleanUp($this->marker, $this->cacheDir);
});

it('lets one of two saves of a post through, one from the bn row and one from the en row', function (string $isolation, string $winner): void {
    $ids = wp10RaceFixtures($this->cacheDir);
    $loser = $winner === 'bn' ? 'en' : 'bn';
    // Both pages were opened before either saved.
    $page = ['bn' => wp10RaceVersion('cms_entries', $ids['bn']), 'en' => wp10RaceVersion('cms_entries', $ids['en'])];

    $run = wp10RaceRun($isolation, $ids['user'],
        fn () => app(SetCmsEntryTopics::class)->handle($ids[$winner], [$ids['heart'], $ids['child']], $page[$winner]),
        fn () => app(SetCmsEntryTopics::class)->handle($ids[$loser], [$ids['diet']], $page[$loser]),
    );

    expect($run)->toBe(['first' => 'ok', 'second' => 'stale_write', 'met' => true])
        ->and(wp10RaceLinks($ids))->toBe(['bn' => [$ids['heart'], $ids['child']], 'en' => [$ids['heart'], $ids['child']], 'orphans' => 0]);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with(['bn', 'en']);

it('refuses the post that takes a topic deleted a moment before as topic_gone', function (string $isolation): void {
    $ids = wp10RaceFixtures($this->cacheDir);
    $topic = wp10RaceVersion('cms_topics', $ids['heart']);
    $page = wp10RaceVersion('cms_entries', $ids['en']);

    $run = wp10RaceRun($isolation, $ids['user'],
        fn () => app(DeleteCmsTopic::class)->handle($ids['heart'], $topic),
        fn () => app(SetCmsEntryTopics::class)->handle($ids['en'], [$ids['child'], $ids['heart']], $page),
    );

    expect($run)->toBe(['first' => 'ok', 'second' => 'topic_gone', 'met' => true])
        ->and(wp10RaceLinks($ids))->toBe(['bn' => [], 'en' => [], 'orphans' => 0]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('refuses the delete of a topic a post took a moment before as topic_in_use', function (string $isolation): void {
    $ids = wp10RaceFixtures($this->cacheDir);
    $topic = wp10RaceVersion('cms_topics', $ids['heart']);
    $page = wp10RaceVersion('cms_entries', $ids['en']);

    $run = wp10RaceRun($isolation, $ids['user'],
        fn () => app(SetCmsEntryTopics::class)->handle($ids['en'], [$ids['child'], $ids['heart']], $page),
        fn () => app(DeleteCmsTopic::class)->handle($ids['heart'], $topic),
    );

    expect($run)->toBe(['first' => 'ok', 'second' => 'topic_in_use', 'met' => true])
        ->and(wp10RaceLinks($ids))->toBe(['bn' => [$ids['child'], $ids['heart']], 'en' => [$ids['child'], $ids['heart']], 'orphans' => 0]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('makes one topic of two with the same slug, and tells the other that it is taken', function (string $isolation): void {
    $ids = wp10RaceFixtures($this->cacheDir);
    $slug = 'race-'.bin2hex(random_bytes(4));

    $run = wp10RaceRun($isolation, $ids['user'],
        fn () => app(SaveCmsTopic::class)->create(wp10RaceTopic($slug, 'First')),
        fn () => app(SaveCmsTopic::class)->create(wp10RaceTopic($slug, 'Second')),
    );
    $names = wp10RaceConnection('wp10_race_check')->table('cms_topics')->where('slug', $slug)->pluck('name_en')->all();
    DB::purge('wp10_race_check');

    expect($run)->toBe(['first' => 'ok', 'second' => 'field slug', 'met' => true])
        ->and($names)->toBe(['First']);
})->with(['READ COMMITTED', 'REPEATABLE READ']);
