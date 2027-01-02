<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\FilmRefused;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Modules\Education\Actions\Films\GiveUpFilm;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Jobs\CollectFilmJob;
use App\Modules\Education\Jobs\DeleteVideoFilesJob;
use App\Modules\Education\Jobs\FetchFilmJob;
use App\Modules\Education\Jobs\StartFilmRunsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Support\FilmFolder;
use App\Modules\Education\Support\FilmOrder;
use App\Modules\Education\Support\FilmResults;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilmFixtures;
use Tests\Support\SignUpFixtures;
use Tests\Support\VideoFixtures;

/*
 * The way of a film from the whole upload to the video (plan-WP-23 decisions 6, 7 and 9), and every end it can have. The cutter is a
 * stand-in here (FilmFixtures); the real one is FilmCutterTest. After every end a second, good film must go through.
 */

beforeEach(function (): void {
    $this->clock = VideoFixtures::boot();
    Queue::fake();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::login($this->doctor);
    $this->video = VideoFixtures::withoutFilm($this->doctor);
});

afterEach(function (): void {
    FilmFixtures::removeObjects();
    File::deleteDirectory(config()->string('core.films.folder'));
});

/** How often this stands in the audit of the video. */
function filmRunAudits(HealthVideo $video, string $action): int
{
    return DB::table('audit_logs')->where('subject_id', $video->id)->where('action', $action)->count();
}

/** A second film of another video goes the whole way, and nothing of the first one is in its way. */
function filmRunNextFilmPasses(): void
{
    $next = VideoFixtures::withoutFilm(VideoFixtures::doctor());
    $run = FilmFixtures::whole($next, 'the film of the next doctor');
    FilmFixtures::wholeWay($run);

    expect($run->refresh()->status)->toBe('done')
        ->and($next->refresh()->status)->toBe('ready');
}

/** @return array{string, int, string|null} the state of the run, its try and its reason */
function filmRunState(HealthVideoRun $run): array
{
    $run->refresh();

    return [$run->status, $run->tries, $run->fail_code];
}

// ---- the good way

it('stores the original before the cutter has seen the film, and gives the cutter numbers only', function (): void {
    $run = FilmFixtures::whole($this->video);
    $pieces = StoredFile::query()->where('object_key', 'like', 'film-pieces/%')->pluck('id')->all();
    FilmFixtures::untilCutting($run);
    foreach (Queue::pushed(DeleteVideoFilesJob::class) as $job) {
        FilmFixtures::run($job);
    }

    $this->video->refresh();
    $original = StoredFile::query()->findOrFail($this->video->source_file_id);
    expect(app(FileStore::class)->read($original))->toBe(FilmFixtures::FILM)
        ->and($original->uploaded_by)->toBe($this->login->id)
        // Nobody can play an original by mistake.
        ->and($original->mime)->toBe('application/octet-stream')
        ->and(FilmFixtures::uploadOf($this->video)->status)->toBe('used')
        ->and(count($pieces))->toBe(5)
        ->and(StoredFile::query()->whereIn('id', $pieces)->whereNull('deleted_at')->count())->toBe(0)
        ->and(file_get_contents(VideoFixtures::folder('in').'/film'))->toBe(FilmFixtures::FILM)
        ->and(FilmFixtures::inFolder())->toEqualCanonicalizing(['in/film', 'in/go', 'in/order'])
        ->and($run->refresh()->cutting_at)->toEqual($this->clock->now());

    $number = hexdec(substr(str_replace('-', '', $run->id), -12));
    expect(file_get_contents(VideoFixtures::folder('in').'/order'))
        ->toBe("{$number}\n1\n900\n10485760\n720\n2250\n96\n2500\n360\n225\n48\n300\n");
});

it('makes a film of a doctor ready, with its cover, its length and one notice', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::wholeWay($run);

    $this->video->refresh();
    $versions = $this->video->renditions()->get()->keyBy('kind');
    expect(filmRunState($run))->toBe(['done', 1, null])
        ->and($run->ended_at)->not->toBeNull()
        ->and($this->video->status)->toBe('ready')
        ->and($this->video->duration_seconds)->toBe(FilmFixtures::SECONDS)
        ->and($this->video->published_at)->toBeNull()
        ->and([$versions['standard']->height, $versions['low_data']->height])->toBe([720, 360])
        ->and($versions['standard']->status)->toBe('ready')
        ->and(app(FileStore::class)->read(StoredFile::query()->findOrFail($versions['standard']->file_id)))->toBe(FilmFixtures::made('standard.mp4'))
        ->and(app(FileStore::class)->read(StoredFile::query()->findOrFail($versions['low_data']->file_id)))->toBe(FilmFixtures::made('low.mp4'))
        ->and($versions['standard']->bitrate_kbps)->toBe(intdiv(strlen(FilmFixtures::made('standard.mp4')) * 8, 6000))
        ->and(count(StoreVideoCover::fileIds((string) $this->video->cover_file_id)))->toBeGreaterThan(1)
        ->and(FilmFixtures::filesOf($this->video))->toBe(['low_data' => 1, 'source' => 1, 'standard' => 1, 'video-covers' => 1])
        ->and(VideoFixtures::notices($this->login, VideoNotices::READY))->toBe(1)
        ->and(filmRunAudits($this->video, 'video.film_ready'))->toBe(1)
        ->and(HealthVideoStatement::query()->count())->toBe(0);
    Queue::assertPushedOn('media', StartFilmRunsJob::class);

    FilmFixtures::idle();
    FilmFixtures::minute();
    expect(FilmFixtures::inFolder())->toBe([]);
    filmRunNextFilmPasses();
});

it('publishes a company film, and writes the promises in the same transaction and not before', function (): void {
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null]);
    $run = FilmFixtures::whole($video);
    FilmFixtures::untilCutting($run);
    expect(HealthVideoStatement::query()->count())->toBe(0);

    FilmFixtures::cut($run);
    FilmFixtures::minute();

    $statement = HealthVideoStatement::query()->sole();
    expect($video->refresh()->status)->toBe('published')
        ->and($video->published_at)->toEqual($this->clock->now())
        ->and([$statement->video_id, $statement->user_id, $statement->source_file_id, $statement->wording_version])
        ->toBe([$video->id, $video->uploaded_by, $video->source_file_id, VideoPromises::VERSION])
        ->and($statement->accepted_at)->toEqual(FilmFixtures::uploadOf($video)->promised_at)
        ->and(filmRunAudits($video, 'video.published'))->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(0);
});

it('never publishes a company film without the promises of its uploader', function (): void {
    $video = VideoFixtures::company(over: ['source_file_id' => null, 'duration_seconds' => null]);
    $run = FilmFixtures::whole($video, upload: ['wording_version' => null, 'promised_at' => null]);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run);

    expect(fn () => FilmFixtures::minute())->toThrow(LogicException::class)
        ->and($video->refresh()->status)->toBe('processing')
        ->and(HealthVideoStatement::query()->count())->toBe(0)
        ->and(FilmFixtures::filesOf($video))->toBe(['source' => 1]);
});

it('publishes the next film of a company video that was taken off', function (): void {
    $video = VideoFixtures::company('unpublished');
    $video->renditions()->delete();
    $video->update(['status' => 'draft', 'source_file_id' => null, 'duration_seconds' => null]);
    $run = FilmFixtures::whole($video);
    FilmFixtures::wholeWay($run);

    $video->refresh();
    expect($video->status)->toBe('published')
        ->and([$video->unpublished_at, $video->unpublished_by, $video->unpublish_reason])->toBe([null, null, null]);
});

it('keeps the cover somebody chose, before the cut or while it goes on', function (bool $isBefore): void {
    $run = FilmFixtures::whole($this->video);
    $choose = function (): string {
        $cover = app(StoreVideoCover::class)->handle($this->video->id, FilmFixtures::made('cover.jpg'), $this->login->id);
        $this->video->refresh()->update(['cover_file_id' => $cover->id]);

        return $cover->id;
    };
    if ($isBefore) {
        $chosen = $choose();
        FilmFixtures::wholeWay($run);
    } else {
        FilmFixtures::untilCutting($run);
        FilmFixtures::cut($run);
        $job = FilmFixtures::look();
        // In the middle of the work of the job, when the clear version was stored.
        $chosen = null;
        StoredFile::created(function (StoredFile $file) use (&$chosen, $choose): void {
            if ($chosen === null && str_contains($file->object_key, '/standard/')) {
                $chosen = '';
                $chosen = $choose();
            }
        });
        FilmFixtures::run($job);
    }

    expect($this->video->refresh()->status)->toBe('ready')
        ->and($this->video->cover_file_id)->toBe($chosen)
        ->and(FilmFixtures::filesOf($this->video)['video-covers'])->toBe(1);
})->with(['before' => true, 'meanwhile' => false]);

it('measures the results against the order they were made with, also when a setting has changed', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    SignUpFixtures::setting('videos.standard_max_height', 480);
    FilmFixtures::cut($run);
    FilmFixtures::minute();

    expect($this->video->refresh()->status)->toBe('ready');
});

it('writes a try, an order and nothing about the film into the queue', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::wholeWay($run);

    foreach ([...Queue::pushed(FetchFilmJob::class), ...Queue::pushed(CollectFilmJob::class)] as $job) {
        expect(serialize($job))->toContain($run->id)->not->toContain($this->video->title);
        expect($job->queue)->toBe('media');
    }
});

// ---- one film at a time

it('begins with the film that waits longest, and with the next one only after its end', function (): void {
    $first = FilmFixtures::whole($this->video);
    $this->clock->advance('1 minute');
    $second = FilmFixtures::whole(VideoFixtures::withoutFilm($this->doctor));

    FilmFixtures::untilCutting($first);
    FilmFixtures::idle();
    expect(FilmFixtures::look())->toBeNull()
        ->and($second->refresh()->status)->toBe('waiting');

    FilmFixtures::cut($first);
    FilmFixtures::minute();
    // The cutter ends itself after a film; until it is back nothing begins.
    FilmFixtures::minute();
    expect($first->refresh()->status)->toBe('done')
        ->and($second->refresh()->status)->toBe('waiting');
    FilmFixtures::idle();
    FilmFixtures::minute();
    expect($second->refresh()->status)->toBe('cutting');
});

it('begins nothing without a fresh sign that the cutter has nothing to do', function (int $age, string $status): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::idle();
    touch(VideoFixtures::folder('signs').'/idle', $this->clock->now()->getTimestamp() - $age);
    FilmFixtures::minute();

    expect($run->refresh()->status)->toBe($status);
})->with([[60, 'cutting'], [61, 'waiting']]);

it('begins nothing while the folder holds more names than may be removed', function (): void {
    $run = FilmFixtures::whole($this->video);
    for ($i = 0; $i <= 1000; $i++) {
        touch(VideoFixtures::folder('out')."/{$i}");
    }
    FilmFixtures::idle();
    FilmFixtures::minute();

    expect(filmRunState($run))->toBe(['waiting', 0, null]);
});

it('waits without losing a try while there is no room, and nobody goes before it', function (): void {
    $run = FilmFixtures::whole($this->video);
    $this->clock->advance('1 minute');
    $next = FilmFixtures::whole(VideoFixtures::withoutFilm($this->doctor), 'small');
    VideoFixtures::freeRoom(10 * 1024 ** 3 + 20);
    FilmFixtures::idle();
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['waiting', 0, null])
        ->and($next->refresh()->status)->toBe('waiting');

    VideoFixtures::freeRoom(PHP_INT_MAX);
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['cutting', 1, null]);
});

it('does nothing while another worker works in the folder', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::idle();
    config(['database.connections.film_other' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('film_other');
    $other->select("SELECT pg_advisory_lock(hashtext('education.film_folder'))");
    try {
        expect(FilmFixtures::look())->toBeNull()
            ->and($run->refresh()->status)->toBe('waiting');
    } finally {
        // Given back by hand: after a connection is closed PostgreSQL lets go of its locks a moment later, which the next look may not see.
        $other->select("SELECT pg_advisory_unlock(hashtext('education.film_folder'))");
        DB::purge('film_other');
    }
    FilmFixtures::minute();
    expect($run->refresh()->status)->toBe('cutting');
});

// ---- the ends (plan-WP-23 decision 7, "The end of a run, exactly")

it('ends for good when the cutter refuses the film or stops by itself, and the next film passes', function (string $word, string $code): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::says($run, 'started');
    FilmFixtures::says($run, 'failed', $word);
    FilmFixtures::minute();

    expect(filmRunState($run))->toBe(['failed', 1, $code])
        ->and([$this->video->refresh()->status, $this->video->fail_code])->toBe(['failed', $code])
        ->and(VideoFixtures::notices($this->login, VideoNotices::FAILED))->toBe(1)
        ->and(filmRunAudits($this->video, 'video.film_failed'))->toBe(1)
        // The original is still there for "Try again".
        ->and(FilmFixtures::filesOf($this->video))->toBe(['source' => 1]);
    filmRunNextFilmPasses();
    expect(filmRunState($run))->toBe(['failed', 1, $code]);
})->with([
    ['not_a_film', 'not_a_film'], ['wrong_kind', 'wrong_kind'], ['too_long', 'too_long'], ['too_short', 'too_short'], ['damaged', 'damaged'],
    ['too_heavy', 'too_heavy'], ['time_up', 'time_up'], ['result_too_big', 'result_too_big'], ['memory_up', 'memory_up'],
    // Not words of the cutter: these two are for us to say. And something nobody knows.
    ['cutter_lost', 'result_refused'], ['given_up', 'result_refused'], ["<script>alert('x')</script>", 'result_refused'],
]);

it('ends for good when PHP does not believe a result, stores nothing of it, and the next film passes', function (array $other): void {
    $secret = tempnam(sys_get_temp_dir(), 'env');
    file_put_contents($secret, 'DB_PASSWORD=not-for-a-film');
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run, array_filter($other, is_string(...)));
    foreach (array_filter($other, fn (mixed $lay): bool => ! is_string($lay)) as $name => $lay) {
        $path = VideoFixtures::folder('out')."/{$name}";
        unlink($path);
        match ($lay) {
            1 => symlink($secret, $path),
            2 => posix_mkfifo($path, 0666),
            default => null,
        };
    }
    FilmFixtures::minute();
    unlink($secret);

    expect(filmRunState($run))->toBe(['failed', 1, 'result_refused'])
        ->and($this->video->refresh()->status)->toBe('failed')
        ->and($this->video->renditions()->count())->toBe(0)
        ->and(FilmFixtures::filesOf($this->video))->toBe(['source' => 1]);
    filmRunNextFilmPasses();
})->with([
    'a web page' => [['standard.mp4' => '<html><script>alert(1)</script></html>']],
    'a film cut off' => [fn (): array => ['low.mp4' => substr(FilmFixtures::made('low.mp4'), 0, 20_000)]],
    'the clear version in the place of the small one' => [fn (): array => ['low.mp4' => FilmFixtures::made('standard.mp4')]],
    'a film of another length' => [fn (): array => ['standard.mp4' => (string) file_get_contents(base_path('tests/Fixtures/videos/test-clip-standard.mp4'))]],
    'a film whose head is empty' => [function (): array {
        $film = FilmFixtures::made('low.mp4');
        $head = strpos($film, 'mvhd') - 4;
        $moov = strpos($film, 'moov') - 4;
        $film = substr_replace($film, pack('N', 8).'mvhd', $head, 108);

        return ['low.mp4' => substr_replace($film, pack('N', unpack('N', $film, $moov)[1] - 100), $moov, 4)];
    }],
    'more points than the small version can have' => [fn (): array => ['low.mp4' => str_replace(
        [pack('n2', 640, 360), pack('N2', 640 << 16, 360 << 16)], [pack('n2', 1082, 360), pack('N2', 1082 << 16, 360 << 16)], FilmFixtures::made('low.mp4'))]],
    'a higher level than the small version can have' => [fn (): array => ['low.mp4' => str_replace(
        ["\x01\x64\0\x1E\xFF", "\x67\x64\0\x1E"], ["\x01\x64\0\x20\xFF", "\x67\x64\0\x20"], FilmFixtures::made('low.mp4'))]],
    'a higher level than the clear version can have' => [fn (): array => ['standard.mp4' => str_replace(
        ["\x01\x64\0\x1F\xFF", "\x67\x64\0\x1F"], ["\x01\x64\0\x29\xFF", "\x67\x64\0\x29"], FilmFixtures::made('standard.mp4'))]],
    'no cover' => [['cover.jpg' => 3]],
    'a cover that is no picture' => [['cover.jpg' => '<svg onload="alert(1)"/>']],
    'a link to our secrets' => [['standard.mp4' => 1]],
    'a link in the place of the cover' => [['cover.jpg' => 1]],
    'a pipe' => [['low.mp4' => 2]],
    'nothing' => [['standard.mp4' => 3]],
]);

it('takes an error of PHP while it reads a version for a refusal, so that no form of a film can hold up the next ones', function (): void {
    $closed = fopen('php://memory', 'r');
    fclose($closed);

    expect(fn () => FilmResults::film($closed))->toThrow(FilmRefused::class, 'an unexpected form (TypeError');
});

it('tries a lost film again, three times in all, and then says that the server was the reason', function (Closure $lose): void {
    $run = FilmFixtures::whole($this->video);
    foreach ([1, 2, 3] as $try) {
        FilmFixtures::untilCutting($run);
        expect(filmRunState($run))->toBe(['cutting', $try, null])
            ->and(file_get_contents(VideoFixtures::folder('in').'/film'))->toBe(FilmFixtures::FILM);
        $lose($run, $this->clock);
        expect(FilmFixtures::look())->toBeNull();
        if ($try < 3) {
            expect(filmRunState($run))->toBe(['waiting', $try, null])
                ->and([$run->cutting_at, $run->seconds])->toBe([null, null])
                ->and($this->video->refresh()->status)->toBe('processing');
        }
    }

    expect(filmRunState($run))->toBe(['failed', 3, 'cutter_lost'])
        ->and($this->video->refresh()->fail_code)->toBe('cutter_lost')
        ->and(VideoFixtures::notices($this->login, VideoNotices::FAILED))->toBe(1);
    filmRunNextFilmPasses();
})->with([
    'the cutter says so after a restart' => [function (HealthVideoRun $run): void {
        FilmFixtures::says($run, 'started');
        FilmFixtures::says($run, 'lost');
    }],
    'the cutter says nothing until 5 minutes after its time' => [function (HealthVideoRun $run, $clock): void {
        FilmFixtures::says($run, 'started');
        FilmFixtures::says($run, 'length', '100');
        $clock->advance('28 minutes 19 seconds');
        FilmFixtures::look();
        expect($run->refresh()->status)->toBe('cutting')->and($run->seconds)->toBe(100);
        $clock->advance('2 seconds');
    }],
    'the cutter never began' => [fn (HealthVideoRun $run, $clock) => $clock->advance((15 + 8 * 15).' minutes 1 second')],
    'the folder was emptied by a restart of the server' => [function (HealthVideoRun $run, $clock): void {
        File::cleanDirectory(VideoFixtures::folder('in'));
        File::cleanDirectory(VideoFixtures::folder('signs'));
        FilmFixtures::look();
        expect($run->refresh()->status)->toBe('cutting');
        $clock->advance('4 minutes');
    }],
]);

it('takes no sign of an older try or another run', function (string $sign, string $word): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    [$number] = explode(' ', FilmOrder::mark($run));
    foreach (["{$number} 2", "{$number} 0", "{$number}", '1 1', '', "{$number}1 1"] as $mark) {
        file_put_contents(VideoFixtures::folder('signs')."/{$sign}", trim("{$mark} {$word}")."\n");
        expect(FilmFixtures::look())->toBeNull()
            ->and(filmRunState($run))->toBe(['cutting', 1, null])
            ->and($run->seconds)->toBeNull();
    }
})->with([['done', ''], ['failed', 'damaged'], ['lost', ''], ['length', '6']]);

// ---- a worker killed between two steps

it('goes on when a worker was killed before it fetched the film', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::idle();
    $lostJob = FilmFixtures::look();
    expect($run->refresh()->status)->toBe('fetching');

    $this->clock->advance('3 minutes');
    FilmFixtures::minute();
    expect($run->refresh()->status)->toBe('fetching');
    $this->clock->advance('1 second');
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['waiting', 1, null]);

    FilmFixtures::untilCutting($run);
    expect(filmRunState($run))->toBe(['cutting', 2, null]);
    // The lost job comes after all.
    file_put_contents(VideoFixtures::folder('in').'/film', 'untouched');
    FilmFixtures::run($lostJob);
    expect(filmRunState($run))->toBe(['cutting', 2, null])
        ->and(file_get_contents(VideoFixtures::folder('in').'/film'))->toBe('untouched');
});

it('goes on when a worker was killed after the original lay in the store and before the video named it', function (): void {
    $run = FilmFixtures::whole($this->video);
    app(FileStore::class)->storeGenerated(ObjectPath::healthVideoSource($this->video->id), FilmFixtures::FILM, 'application/octet-stream');
    FilmFixtures::idle();
    FilmFixtures::look();
    $this->clock->advance('4 minutes');
    FilmFixtures::minute();
    FilmFixtures::untilCutting($run);

    expect(filmRunState($run))->toBe(['cutting', 2, null])
        ->and(FilmFixtures::filesOf($this->video->refresh()))->toBe(['source' => 1]);
});

it('goes on from the original when a worker was killed before `go`', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    unlink(VideoFixtures::folder('in').'/go');
    $source = $this->video->refresh()->source_file_id;

    $this->clock->advance('3 minutes 1 second');
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['waiting', 1, null]);
    FilmFixtures::wholeWay($run);
    expect(filmRunState($run))->toBe(['done', 2, null])
        ->and($this->video->refresh()->source_file_id)->toBe($source);
});

it('takes the results again when a worker was killed while it stored them', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run);
    FilmFixtures::look();
    // What the killed worker had stored already.
    app(FileStore::class)->storeGenerated(ObjectPath::healthVideoRendition($this->video->id, 'standard'), 'half', 'video/mp4', createdBy: SystemActor::ID);

    $this->clock->advance('3 minutes 1 second');
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['done', 1, null])
        ->and($this->video->refresh()->status)->toBe('ready');

    // The first look after the end takes away what nobody names.
    FilmFixtures::idle();
    FilmFixtures::minute();
    expect(FilmFixtures::filesOf($this->video))->toBe(['low_data' => 1, 'source' => 1, 'standard' => 1, 'video-covers' => 1]);
});

it('cuts again when the results are gone while they were checked', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run);
    $job = FilmFixtures::look();
    app(FilmFolder::class)->clear();
    FilmFixtures::run($job);

    expect(filmRunState($run))->toBe(['waiting', 1, null]);
    FilmFixtures::wholeWay($run);
    expect(filmRunState($run))->toBe(['done', 2, null]);
});

it('empties the folder when a worker was killed between the end of a run and the emptying', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::wholeWay($run);
    expect(FilmFixtures::inFolder())->not->toBe([]);
    filmRunNextFilmPasses();
});

// ---- the store away in the middle

it('keeps the film when the store does not answer while it is fetched', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::idle();
    $job = FilmFixtures::look();
    FilmFixtures::withoutStore(fn () => expect(fn () => FilmFixtures::run($job))->toThrow(RuntimeException::class));
    expect(filmRunState($run))->toBe(['fetching', 1, null])
        ->and(FilmFixtures::uploadOf($this->video)->status)->toBe('complete')
        ->and(FilmFixtures::inFolder())->not->toContain('in/go');

    $this->clock->advance('4 minutes');
    FilmFixtures::minute();
    FilmFixtures::wholeWay($run);
    expect(filmRunState($run))->toBe(['done', 2, null]);
});

it('keeps the results when the store does not answer while they are stored, and takes them later', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run);
    $job = FilmFixtures::look();
    FilmFixtures::withoutStore(fn () => expect(fn () => FilmFixtures::run($job))->toThrow(Throwable::class));
    expect(filmRunState($run))->toBe(['checking', 1, null]);

    $this->clock->advance('3 minutes 1 second');
    FilmFixtures::minute();
    expect(filmRunState($run))->toBe(['done', 1, null])
        ->and(FilmFixtures::filesOf($this->video->refresh()))->toBe(['low_data' => 1, 'source' => 1, 'standard' => 1, 'video-covers' => 1]);
});

it('does not wait for ever for a store that never takes the results', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run);
    FilmFixtures::look();
    // 15 minutes, 8 times 6 seconds, and an hour.
    $this->clock->advance('75 minutes 49 seconds');
    expect(FilmFixtures::look())->toBeNull()
        ->and(filmRunState($run))->toBe(['waiting', 1, null]);
});

it('loses a try and no film when a piece is not what arrived', function (Closure $break): void {
    $run = FilmFixtures::whole($this->video);
    $break(FilmFixtures::uploadOf($this->video)->id);
    FilmFixtures::idle();

    expect(fn () => FilmFixtures::minute())->toThrow(RuntimeException::class, 'not the film that arrived')
        ->and(filmRunState($run))->toBe(['fetching', 1, null])
        ->and($this->video->refresh()->source_file_id)->toBeNull()
        ->and(FilmFixtures::filesOf($this->video))->toBe([])
        ->and(FilmFixtures::inFolder())->not->toContain('in/go');
})->with([
    'one is missing' => [fn (string $upload) => DB::table('health_video_upload_pieces')->where('upload_id', $upload)->where('number', 3)->delete()],
    'the last one is missing' => [fn (string $upload) => DB::table('health_video_upload_pieces')->where('upload_id', $upload)->where('number', 5)->delete()],
    'one has other bytes' => [function (string $upload): void {
        $other = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoPiece($upload, 2), '0123456789', 'application/octet-stream');
        DB::table('health_video_upload_pieces')->where('upload_id', $upload)->where('number', 2)->update(['file_id' => $other->id]);
    }],
]);

// ---- staff: give up, try again

it('gives up in every step, names who did it, and the next film passes', function (string $step): void {
    $run = FilmFixtures::whole($this->video);
    $job = null;
    if ($step !== 'waiting') {
        FilmFixtures::idle();
        $job = FilmFixtures::look();
    }
    if (in_array($step, ['cutting', 'checking'], true)) {
        FilmFixtures::run($job);
        FilmFixtures::says($run, 'started');
    }
    if ($step === 'checking') {
        FilmFixtures::cut($run);
        $job = FilmFixtures::look();
    }
    expect($run->refresh()->status)->toBe($step);
    $staff = VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/run/give-up")->assertStatus(303);
    // The page says it (show.test.tsx). Said here too, two equal messages lay on each other.
    expect(session()->get('inertia.flash_data.toast'))->toBeNull();
    // The worker is late: it finds the film given up.
    if ($job !== null && $step !== 'cutting') {
        FilmFixtures::run($job);
    }
    // Pressed twice it is done once.
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/run/give-up")->assertStatus(303);

    expect(filmRunState($run))->toBe(['failed', $step === 'waiting' ? 0 : 1, 'given_up'])
        ->and($run->ended_by)->toBe($staff->id)
        ->and([$this->video->refresh()->status, $this->video->fail_code])->toBe(['failed', 'given_up'])
        ->and(filmRunAudits($this->video, 'video.film_given_up'))->toBe(1)
        ->and(filmRunAudits($this->video, 'video.film_failed'))->toBe(0)
        ->and(VideoFixtures::notices($this->login, VideoNotices::FAILED))->toBe(1)
        ->and(FilmFixtures::uploadOf($this->video)->status)->toBe(in_array($step, ['waiting', 'fetching'], true) ? 'ended' : 'used')
        ->and(FilmFixtures::filesOf($this->video))->toBe(in_array($step, ['waiting', 'fetching'], true) ? [] : ['source' => 1]);
    Queue::assertPushed(StartFilmRunsJob::class);

    // The next look takes `go` away, also while the cutter still works.
    FilmFixtures::minute();
    expect(FilmFixtures::inFolder())->toBe([]);
    filmRunNextFilmPasses();
})->with(['waiting', 'fetching', 'cutting', 'checking']);

it('keeps nothing when staff give up while a worker stores the original or the versions', function (string $kind): void {
    $run = FilmFixtures::whole($this->video);
    $staff = VideoFixtures::onAdmin('ML');
    FilmFixtures::idle();
    $job = FilmFixtures::look();
    if ($kind === 'low_data') {
        FilmFixtures::run($job);
        FilmFixtures::cut($run);
        $job = FilmFixtures::look();
    }
    $isDone = false;
    StoredFile::created(function (StoredFile $file) use (&$isDone, $kind): void {
        if (! $isDone && str_contains($file->object_key, "/{$kind}/")) {
            $isDone = true;
            app(GiveUpFilm::class)->handle(auth()->user(), test()->video->id);
        }
    });
    FilmFixtures::run($job);

    expect($isDone)->toBeTrue()
        ->and(filmRunState($run))->toBe(['failed', 1, 'given_up'])
        ->and($run->ended_by)->toBe($staff->id)
        ->and($this->video->refresh()->renditions()->count())->toBe(0)
        ->and(FilmFixtures::filesOf($this->video))->toBe($kind === 'low_data' ? ['source' => 1] : [])
        ->and(FilmFixtures::inFolder())->not->toContain($kind === 'low_data' ? 'in/nothing' : 'in/go');
})->with(['source', 'low_data']);

it('has nothing to give up when nothing is under way', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$video->id}/run/give-up")->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect($video->refresh()->status)->toBe($state);
})->with(['draft', 'ready', 'failed', 'in_review', 'published']);

it('tries a failed film again from the original, once, however often it is pressed', function (): void {
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::says($run, 'failed', 'memory_up');
    FilmFixtures::minute();
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/run/try-again")->assertStatus(303);
    // The page says it (show.test.tsx). Said here too, two equal messages lay on each other.
    expect(session()->get('inertia.flash_data.toast'))->toBeNull();
    VideoFixtures::send('POST', "/admin/videos/{$this->video->id}/run/try-again")->assertStatus(409)->assertJsonPath('code', 'nothing_to_try');

    $second = HealthVideoRun::query()->where('video_id', $this->video->id)->where('status', 'waiting')->sole();
    expect([$this->video->refresh()->status, $this->video->fail_code])->toBe(['processing', null])
        ->and($second->tries)->toBe(0)
        ->and(filmRunState($run))->toBe(['failed', 1, 'memory_up'])
        ->and(filmRunAudits($this->video, 'video.film_tried_again'))->toBe(1);

    FilmFixtures::wholeWay($second);
    expect($this->video->refresh()->status)->toBe('ready');
});

it('has nothing to try again without a failed film and its original', function (string $case): void {
    $video = match ($case) {
        'never stored' => VideoFixtures::video($this->doctor, 'failed', ['source_file_id' => null, 'duration_seconds' => null]),
        'deleted' => VideoFixtures::video($this->doctor, 'failed'),
        default => VideoFixtures::video($this->doctor, $case),
    };
    if ($case === 'deleted') {
        DB::table('files')->where('id', $video->source_file_id)->update(['deleted_at' => now()]);
    }
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$video->id}/run/try-again")->assertStatus(409)->assertJsonPath('code', 'nothing_to_try');
    expect(HealthVideoRun::query()->count())->toBe(0);
})->with(['never stored', 'deleted', 'draft', 'ready', 'published', 'unpublished']);

it('lets a content editor do both for a company film and for no other', function (string $button): void {
    $own = VideoFixtures::company('failed');
    $doctors = VideoFixtures::video($this->doctor, 'failed');
    if ($button === 'give-up') {
        foreach ([$own, $doctors] as $video) {
            $video->update(['status' => 'processing', 'fail_code' => null]);
            VideoFixtures::run($video);
        }
    }
    VideoFixtures::onAdmin('CE');

    VideoFixtures::send('POST', "/admin/videos/{$own->id}/run/{$button}")->assertStatus(303);
    VideoFixtures::send('POST', "/admin/videos/{$doctors->id}/run/{$button}")->assertStatus(404);
})->with(['give-up', 'try-again']);

it('says nothing of the film in the log', function (): void {
    Log::spy();
    $run = FilmFixtures::whole($this->video);
    FilmFixtures::untilCutting($run);
    FilmFixtures::cut($run, ['standard.mp4' => '<html>SECRET</html>']);
    FilmFixtures::minute();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'film.result_refused'
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'SECRET') && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $this->video->title));
});
