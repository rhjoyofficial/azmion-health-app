<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The stale save, with two real connections and real commits (shared base of WP-08 and WP-09, piece 6;
 * plan-WP-09 decision 53, plan-WP-08 decision 8), at READ COMMITTED and REPEATABLE READ.
 *
 * Two people open the same record and both press Save. The test forks two child processes (pcntl), each with its
 * OWN database connection (the house pattern of FactorsRaceTest: the inherited sockets are never touched, the
 * child ends with SIGKILL so no destructor runs). They wait at a barrier, then both run the same save:
 * DB::transaction(check, write, touch) with two attempts. Exactly one may pass. ETag::check() locks the row with a
 * no-op UPDATE and compares in that statement, so the second save waits for the first and then sees its version;
 * at REPEATABLE READ the waiter's serialization failure is retried once and then refused the same way.
 *
 * The last case is the counter-proof: the same two saves comparing BEFORE the lock both pass. That is the bug the
 * helper exists to stop, so the cases above are not green by accident.
 *
 * The row is a committed `areas` country (no parent, nothing points at it), removed at the end.
 *
 * The cases at the end are the independent verifier's scenario S7 (finding C-1): a writer that never calls
 * ETag::touch(). The version must move all the same, or a save from the older page writes over that change.
 */

const STALE_RACE_CHILD = 'stale_race_child';
const STALE_RACE_SETUP = 'stale_race_setup';

/** A second and third connection of the test database: one for committed fixtures, one more for the counter-proof. */
function staleRaceConnection(string $name, ?string $isolation = null): void
{
    $config = config('database.connections.'.config('database.default'));
    if ($isolation !== null) {
        $config['isolation_level'] = strtolower($isolation);
    }
    config(["database.connections.{$name}" => $config]);
    DB::purge($name);
}

/** Commits one area row and gives its id. */
function staleRaceRow(): string
{
    staleRaceConnection(STALE_RACE_SETUP);
    $id = (string) Str::uuid7();
    DB::connection(STALE_RACE_SETUP)->table('areas')->insert([
        'id' => $id, 'level' => 'country', 'code' => 'T-RACE-'.Str::upper(Str::random(10)), 'name_en' => 'As the page showed it',
        'name_bn' => 'পরীক্ষা', 'sort' => 1,
    ]);

    return $id;
}

function staleRaceRemove(string $id): void
{
    DB::connection(STALE_RACE_SETUP)->table('areas')->where('id', $id)->delete();
    DB::purge(STALE_RACE_SETUP);
}

/**
 * Runs $work in two forked children at once, each on its own connection at $isolation, and returns what each one
 * ended with, sorted: 'ok', 'stale_write', or 'error: <class>: <message>'.
 *
 * @param  Closure(int): mixed  $work  gets the child's number
 * @return list<string>
 */
function staleRaceParallel(string $isolation, Closure $work): array
{
    staleRaceConnection(STALE_RACE_CHILD, $isolation);

    $children = [];
    for ($number = 0; $number < 2; $number++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            throw new RuntimeException('staleRaceParallel: no socket pair');
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('staleRaceParallel: fork failed');
        }
        if ($pid === 0) {
            fclose($pair[0]);
            staleRaceChild($pair[1], $number, $work);
        }
        fclose($pair[1]);
        $children[$pid] = $pair[0];
    }

    // Barrier: both children have their connection open, then both start together.
    foreach ($children as $socket) {
        if (fread($socket, 5) !== 'ready') {
            throw new RuntimeException('staleRaceParallel: a child did not get ready');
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
function staleRaceChild(mixed $socket, int $number, Closure $work): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $result = 'error: no result';
    try {
        DB::setDefaultConnection(STALE_RACE_CHILD);
        DB::connection(STALE_RACE_CHILD)->statement("SET lock_timeout = '10s'");
        fwrite($socket, 'ready');
        fread($socket, 1);
        try {
            $work($number);
            $result = 'ok';
        } catch (StaleWrite) {
            $result = StaleWrite::CODE;
        } catch (Throwable $e) {
            $result = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
        }
    } catch (Throwable $e) {
        $result = 'error: setup: '.$e->getMessage();
    } finally {
        fwrite($socket, $result);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

it('lets exactly one of two saves from the same page through', function (string $isolation): void {
    $id = staleRaceRow();

    try {
        $page = (string) ETag::of('areas', $id, STALE_RACE_SETUP);

        $results = staleRaceParallel($isolation, function (int $number) use ($id, $page): void {
            // The save as every Action writes it: check inside the transaction, write, touch. Two attempts, so
            // the waiter's serialization failure at REPEATABLE READ is run again and then refused as stale.
            DB::transaction(function () use ($id, $page, $number): void {
                ETag::check('areas', $id, $page);
                // Hold the row a moment: the other save is certainly waiting on it by now.
                usleep(300_000);
                DB::table('areas')->where('id', $id)->update(['name_en' => "Saved by {$number}"]);
                ETag::touch('areas', $id);
            }, 2);
        });

        $stored = DB::connection(STALE_RACE_SETUP)->table('areas')->where('id', $id)->value('name_en');

        expect($results)->toBe(['ok', 'stale_write'])
            ->and($stored)->toBeIn(['Saved by 0', 'Saved by 1'])
            // The page's version is gone: a third save from that page is refused too.
            ->and(ETag::of('areas', $id, STALE_RACE_SETUP))->not->toBe($page);
    } finally {
        staleRaceRemove($id);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('refuses a save whose page is older than a commit made on another connection', function (string $isolation): void {
    $id = staleRaceRow();

    try {
        $page = (string) ETag::of('areas', $id, STALE_RACE_SETUP);

        // Another person saves first, on their own connection, and commits.
        $fresh = DB::connection(STALE_RACE_SETUP)->transaction(function () use ($id, $page): string {
            ETag::check('areas', $id, $page, STALE_RACE_SETUP);
            DB::connection(STALE_RACE_SETUP)->table('areas')->where('id', $id)->update(['name_en' => 'The first save']);

            return ETag::touch('areas', $id, STALE_RACE_SETUP);
        });

        $results = staleRaceParallel($isolation, function (int $number) use ($id, $page, $fresh): void {
            DB::transaction(function () use ($id, $page, $fresh, $number): void {
                // Child 0 still has the old page; child 1 reloaded and has the fresh version.
                ETag::check('areas', $id, $number === 0 ? $page : $fresh);
                DB::table('areas')->where('id', $id)->update(['name_en' => "Saved by {$number}"]);
                ETag::touch('areas', $id);
            }, 2);
        });

        expect($results)->toBe(['ok', 'stale_write'])
            ->and(DB::connection(STALE_RACE_SETUP)->table('areas')->where('id', $id)->value('name_en'))->toBe('Saved by 1');
    } finally {
        staleRaceRemove($id);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('is the counter-proof: comparing before the lock lets both saves through at READ COMMITTED', function (): void {
    $id = staleRaceRow();
    staleRaceConnection('stale_race_other');

    try {
        $page = (string) ETag::of('areas', $id, STALE_RACE_SETUP);
        $one = DB::connection(STALE_RACE_SETUP);
        $two = DB::connection('stale_race_other');

        // The wrong way, step by step on two connections: both read the version and compare it in PHP, with no lock.
        $one->beginTransaction();
        $two->beginTransaction();
        $bothFresh = ETag::matches($page, (string) ETag::of('areas', $id, STALE_RACE_SETUP))
            && ETag::matches($page, (string) ETag::of('areas', $id, 'stale_race_other'));

        $one->table('areas')->where('id', $id)->update(['name_en' => 'The first save']);
        ETag::touch('areas', $id, STALE_RACE_SETUP);
        $one->commit();

        // The second save already "passed" its compare, so it writes over the first without ever seeing it.
        $two->table('areas')->where('id', $id)->update(['name_en' => 'The second save, over the first']);
        $two->commit();

        expect($bothFresh)->toBeTrue()
            ->and($one->table('areas')->where('id', $id)->value('name_en'))->toBe('The second save, over the first');

        // The right way at the same point: the check inside the second save's transaction refuses it.
        expect(fn () => $two->transaction(fn () => ETag::check('areas', $id, $page, 'stale_race_other')))->toThrow(StaleWrite::class);
    } finally {
        while ($two->transactionLevel() > 0) {
            $two->rollBack();
        }
        while ($one->transactionLevel() > 0) {
            $one->rollBack();
        }
        DB::purge('stale_race_other');
        staleRaceRemove($id);
    }
});

it('refuses a save from a page older than a committed write that never called touch()', function (string $isolation): void {
    $id = staleRaceRow();
    staleRaceConnection(STALE_RACE_CHILD, $isolation);

    try {
        $writer = DB::connection(STALE_RACE_SETUP);
        $saver = DB::connection(STALE_RACE_CHILD);
        $page = (string) ETag::of('areas', $id, STALE_RACE_SETUP);

        // A writer that knows nothing of versions: a plain query-builder update, committed at once.
        $writer->table('areas')->where('id', $id)->update(['name_en' => 'Changed by a writer without touch']);
        $afterWriter = (string) ETag::of('areas', $id, STALE_RACE_SETUP);

        // The save from the page that was opened before that write, as every Action writes it.
        $save = 'ok';
        try {
            $saver->transaction(function () use ($saver, $id, $page): void {
                ETag::check('areas', $id, $page, STALE_RACE_CHILD);
                $saver->table('areas')->where('id', $id)->update(['name_en' => 'The older page wrote over it']);
                ETag::touch('areas', $id, STALE_RACE_CHILD);
            }, 2);
        } catch (StaleWrite) {
            $save = StaleWrite::CODE;
        }

        expect($saver->scalar('SHOW transaction_isolation'))->toBe(strtolower($isolation))
            ->and($afterWriter)->not->toBe($page)
            ->and($save)->toBe(StaleWrite::CODE)
            ->and($writer->table('areas')->where('id', $id)->value('name_en'))->toBe('Changed by a writer without touch');
    } finally {
        DB::purge(STALE_RACE_CHILD);
        staleRaceRemove($id);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('gives a new version to each of two writes that set updated_at from Carbon inside one second', function (string $isolation): void {
    $id = staleRaceRow();
    staleRaceConnection(STALE_RACE_CHILD, $isolation);

    try {
        $writer = DB::connection(STALE_RACE_CHILD);
        // The query builder writes a Carbon time without its microseconds: both writes store the same second.
        $time = CarbonImmutable::parse('2031-05-01 08:00:00.100000 UTC');

        $writer->transaction(fn () => $writer->table('areas')->where('id', $id)->update(['name_en' => 'Builder 1', 'updated_at' => $time]));
        $one = (string) ETag::of('areas', $id, STALE_RACE_SETUP);
        $writer->transaction(fn () => $writer->table('areas')->where('id', $id)->update(['name_en' => 'Builder 2', 'updated_at' => $time->addMicroseconds(700_000)]));
        $two = (string) ETag::of('areas', $id, STALE_RACE_SETUP);

        // A page that was opened between the two writes must not pass for fresh after the second.
        expect($two)->not->toBe($one)
            ->and(fn () => $writer->transaction(fn () => ETag::check('areas', $id, $one, STALE_RACE_CHILD)))->toThrow(StaleWrite::class);
    } finally {
        DB::purge(STALE_RACE_CHILD);
        staleRaceRemove($id);
    }
})->with(['READ COMMITTED', 'REPEATABLE READ']);
