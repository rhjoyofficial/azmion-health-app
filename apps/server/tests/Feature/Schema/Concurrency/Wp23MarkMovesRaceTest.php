<?php

declare(strict_types=1);

use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Education\Actions\Staff\MarkShownPerson;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;
use Tests\Support\RaceTurn;
use Tests\Support\VideoFixtures;

/*
 * Staff mark a film (plan-WP-23 decision 31) while its doctor moves the video: sends it, takes it back, opens it again or chooses
 * another film. Both orders, at READ COMMITTED and at REPEATABLE READ, with real connections and real commits in forked children, as
 * in Wp10RaceTest: the first one writes and keeps its transaction open until the database says that the second waits for it.
 *
 * What must never be the end: a video that can be played or sent on and carries the mark, or a mark on another film than the one the
 * page showed. The Actions of the doctor are group C's; here each does what the contract says of it: lock the row, ask
 * VideoStates::assertMove(), write.
 */

const WP23_RACE_CHILD = 'wp23_moves_child';

/** The move of the doctor in one transaction, tried again after a serialization error. */
function wp23RaceDoctor(string $videoId, string $what): void
{
    DB::transaction(function () use ($videoId, $what): void {
        $video = HealthVideo::query()->whereKey($videoId)->lockForUpdate()->firstOrFail();
        $to = ['send' => 'in_review', 'take back' => 'ready', 'open again' => 'ready', 'another film' => 'draft'][$what];
        VideoStates::assertMove($video, $to);
        // An old review must not count: its two fields are emptied on the way to ready and to draft.
        $noReview = ['reviewed_at' => null, 'reviewed_by' => null];
        $video->update(['status' => $to] + match ($what) {
            'send' => ['submitted_at' => now()],
            'another film' => $noReview + ['source_file_id' => null, 'duration_seconds' => null, 'cover_file_id' => null, 'caption_file_id' => null],
            default => $noReview,
        });
        if ($what === 'another film') {
            $video->renditions()->delete();
        }
    }, 2);
}

/**
 * Runs the closures in children of their own, each on its own connection. Of two, the first holds what it locked until the second
 * waits for it. An end is "ok", the code of the refusal, or "error: ...".
 *
 * @param  list<Closure(): void>  $work
 * @return array{ends: list<string>, met: bool}
 */
function wp23RaceRun(string $isolation, array $work): array
{
    $config = config('database.connections.'.config('database.default'));
    $config['isolation_level'] = strtolower($isolation);
    config(['database.connections.'.WP23_RACE_CHILD => $config]);
    DB::purge(WP23_RACE_CHILD);

    $turn = RaceTurn::path();
    $met = $turn.'-met';
    if (count($work) === 2) {
        [$first, $second] = $work;
        $work = [
            function () use ($first, $turn, $met): void {
                try {
                    DB::transaction(function () use ($first, $turn, $met): void {
                        $first();
                        RaceTurn::signal($turn);
                        $deadline = hrtime(true) + 8_000_000_000;
                        while (hrtime(true) < $deadline) {
                            if (DB::scalar('SELECT count(*) FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid))') > 0) {
                                RaceTurn::signal($met);

                                return;
                            }
                            usleep(5_000);
                        }
                    });
                } finally {
                    // Refused: nothing is held, and the second one need not wait.
                    RaceTurn::signal($turn);
                }
            },
            function () use ($second, $turn): void {
                RaceTurn::await($turn);
                $second();
            },
        ];
    }

    try {
        $children = [];
        foreach ($work as $run) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
                throw new RuntimeException('wp23RaceRun: no socket pair');
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('wp23RaceRun: fork failed');
            }
            if ($pid === 0) {
                fclose($pair[0]);
                wp23RaceChild($pair[1], $run);
            }
            fclose($pair[1]);
            $children[] = [$pid, $pair[0]];
        }

        $ends = [];
        foreach ($children as [$pid, $socket]) {
            $ends[] = trim((string) stream_get_contents($socket));
            fclose($socket);
            pcntl_waitpid($pid, $status);
        }
        clearstatcache(true, $met);

        return ['ends' => $ends, 'met' => is_file($met)];
    } finally {
        RaceTurn::cleanUp($turn);
        RaceTurn::cleanUp($met);
    }
}

/** The child side: never returns. Keeps every inherited PDO alive (closing one would end the parent's session). */
function wp23RaceChild(mixed $socket, Closure $run): never
{
    $inherited = [];
    foreach (DB::getConnections() as $connection) {
        $inherited[] = $connection->getRawPdo();
        $inherited[] = $connection->getRawReadPdo();
    }
    $end = 'error: no result';
    try {
        DB::setDefaultConnection(WP23_RACE_CHILD);
        DB::connection(WP23_RACE_CHILD)->statement("SET lock_timeout = '15s'");
        $run();
        $end = 'ok';
    } catch (StaleWrite) {
        $end = 'stale_write';
    } catch (VideoProblem $e) {
        $end = $e->problem;
    } catch (Throwable $e) {
        $end = 'error: '.$e::class.': '.str_replace("\n", ' ', $e->getMessage());
    } finally {
        fwrite($socket, $end);
        fflush($socket);
        posix_kill(posix_getpid(), SIGKILL);
    }
    exit(1); // not reached
}

beforeEach(function (): void {
    Queue::fake();
    Gate::before(fn (): bool => true);
    $this->folder = sys_get_temp_dir().'/wp23-moves-'.bin2hex(random_bytes(6));
    $this->marker = CommittedChild::marker();
    $this->ids = ['videos' => [], 'doctors' => []];

    /** A video in $state whose film was sent before. */
    $this->sent = function (string $state): string {
        $made = CommittedChild::run($this->folder, fn (): array => DB::transaction(function () use ($state): array {
            $video = HealthVideo::factory()->at($state)->create()->refresh();
            VideoFixtures::promise($video);

            return ['video' => $video->id, 'doctor' => $video->doctor_id, 'staff' => User::factory()->kind('staff')->create()->id];
        }));
        $this->ids['videos'][] = $made['video'];
        $this->ids['doctors'][] = $made['doctor'];
        $this->staff = $made['staff'];

        return $made['video'];
    };
    $this->read = function (Closure $work): mixed {
        config(['database.connections.wp23_moves_read' => config('database.connections.'.config('database.default'))]);
        DB::purge('wp23_moves_read');
        try {
            return $work('wp23_moves_read');
        } finally {
            DB::purge('wp23_moves_read');
        }
    };
    $this->version = fn (string $video): string => (string) ($this->read)(fn (string $on): ?string => ETag::of('health_videos', $video, $on));
    /** @return array{string, bool} */
    $this->end = fn (string $video): array => ($this->read)(function (string $on) use ($video): array {
        $row = DB::connection($on)->table('health_videos')->where('id', $video)->first();

        return [$row->status, $row->person_shown_at !== null];
    });
    $this->mark = fn (string $video, string $version): Closure => fn () => app(MarkShownPerson::class)
        ->handle(User::query()->findOrFail($this->staff), $video, 'A patient is in the picture.', $version);
});

afterEach(function (): void {
    // The public id is random, so the marker does not find it.
    foreach ($this->ids['videos'] as $id) {
        foreach (['health_video_renditions', 'health_video_statements', 'health_video_reviews'] as $table) {
            CommittedChild::rawChange("DELETE FROM {$table} WHERE video_id = ?", [$id]);
        }
        CommittedChild::rawChange('DELETE FROM health_videos WHERE id = ?', [$id]);
    }
    foreach ($this->ids['doctors'] as $id) {
        CommittedChild::rawChange('DELETE FROM doctors WHERE id = ?', [$id]);
    }
    CommittedChild::cleanUp($this->marker, $this->folder);
});

it('closes the film when the mark is first, and the doctor moves nothing more', function (string $isolation, string $state, string $what): void {
    $video = ($this->sent)($state);

    $run = wp23RaceRun($isolation, [($this->mark)($video, ($this->version)($video)), fn () => wp23RaceDoctor($video, $what)]);

    expect($run)->toBe(['ends' => ['ok', 'film_gone'], 'met' => true])
        ->and(($this->end)($video))->toBe([$state === 'ready' ? 'rejected' : $state, true]);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with([
    'send' => ['ready', 'send'],
    'open again' => ['unpublished', 'open again'],
    'open again what was sent back' => ['rejected', 'open again'],
    'another film' => ['ready', 'another film'],
    'another film after it was taken off' => ['unpublished', 'another film'],
]);

it('refuses the mark during the review, where the tick of the answer says it, and takes it once the doctor has it back', function (string $isolation): void {
    $video = ($this->sent)('in_review');

    $run = wp23RaceRun($isolation, [($this->mark)($video, ($this->version)($video)), fn () => wp23RaceDoctor($video, 'take back')]);
    expect($run['ends'])->toBe(['video_state_changed', 'ok'])
        ->and(($this->end)($video))->toBe(['ready', false]);

    expect(wp23RaceRun($isolation, [($this->mark)($video, ($this->version)($video))])['ends'])->toBe(['ok'])
        ->and(($this->end)($video))->toBe(['rejected', true]);
})->with(['READ COMMITTED', 'REPEATABLE READ']);

it('tells the staff that the page is old when the doctor was first, and the next press closes the film', function (string $isolation, string $state, string $what): void {
    $video = ($this->sent)($state);

    $run = wp23RaceRun($isolation, [fn () => wp23RaceDoctor($video, $what), ($this->mark)($video, ($this->version)($video))]);
    expect($run)->toBe(['ends' => ['ok', 'stale_write'], 'met' => true])
        ->and(($this->end)($video))->toBe(['ready', false]);

    expect(wp23RaceRun($isolation, [($this->mark)($video, ($this->version)($video))])['ends'])->toBe(['ok'])
        ->and(($this->end)($video))->toBe(['rejected', true]);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with([
    'take back' => ['in_review', 'take back'],
    'open again' => ['unpublished', 'open again'],
    'open again what was sent back' => ['rejected', 'open again'],
]);

it('marks nothing when the doctor was first and the video waits for approval or has no film', function (string $isolation, string $state, string $what, string $end): void {
    $video = ($this->sent)($state);

    $run = wp23RaceRun($isolation, [fn () => wp23RaceDoctor($video, $what), ($this->mark)($video, ($this->version)($video))]);

    expect($run)->toBe(['ends' => ['ok', 'video_state_changed'], 'met' => true])
        ->and(($this->end)($video))->toBe([$end, false]);
})->with(['READ COMMITTED', 'REPEATABLE READ'])->with([
    'send' => ['ready', 'send', 'in_review'],
    'another film' => ['ready', 'another film', 'draft'],
    'another film after it was taken off' => ['unpublished', 'another film', 'draft'],
]);
