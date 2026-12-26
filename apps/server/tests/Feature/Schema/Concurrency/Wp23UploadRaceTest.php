<?php

declare(strict_types=1);

use App\Core\Files\FreeRoom;
use App\Core\Files\Models\StoredFile;
use App\Models\User;
use App\Modules\Education\Actions\Upload\CompleteUpload;
use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Actions\Upload\OpenUpload;
use App\Modules\Education\Actions\Upload\StopUpload;
use App\Modules\Education\Actions\Upload\TakePiece;
use App\Modules\Education\Jobs\EndOldUploadsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CommittedChild;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\VideoFixtures;

/*
 * Two requests about one film at the same moment (plan-WP-23 decisions 2 and 4), on two real connections with committed rows, at
 * READ COMMITTED and at REPEATABLE READ: two tabs, a double press, "another film" or the clean-up in the middle.
 *
 * The second request comes at the worst moment of the first one: a listener on the first model event of the first request runs
 * the whole second request on the other connection, commits it, and lets the first one go on with what it has read.
 */

const UPLOAD_RACE_FILM = 2500;
const UPLOAD_RACE_PIECE = 1000;
const UPLOAD_RACE_SETTINGS = ['videos.max_upload_mb' => '2000', 'videos.upload_hours' => '48', 'videos.unfinished_per_person' => '3', 'videos.min_free_gb' => '50'];

beforeEach(function (): void {
    Queue::fake();
    Gate::before(fn (): bool => true);
    Cache::forever(FreeRoom::CACHE_KEY, ['bytes' => PHP_INT_MAX]);

    $this->folder = sys_get_temp_dir().'/wp23-upload-'.bin2hex(random_bytes(6));
    $this->marker = CommittedChild::marker();
    $this->ids = CommittedChild::run($this->folder, fn (): array => DB::transaction(function (): array {
        // Both connections read them, so they are committed too.
        foreach (UPLOAD_RACE_SETTINGS as $key => $value) {
            SettingsFixtures::definition($key, ['default_value' => $value, 'max_value' => '10000']);
        }
        $staff = User::factory()->kind('staff')->create()->id;
        $empty = ['source_file_id' => null, 'duration_seconds' => null, 'uploaded_by' => $staff];

        return [
            'staff' => $staff, 'colleague' => User::factory()->kind('staff')->create()->id, 'third' => User::factory()->kind('staff')->create()->id,
            'video' => HealthVideo::factory()->company()->create($empty)->id, 'second' => HealthVideo::factory()->company()->create($empty)->id,
        ];
    }));
    $this->default = DB::getDefaultConnection();
    $this->connect = function (string $isolation): void {
        foreach (['wp23_first', 'wp23_second'] as $name) {
            config(["database.connections.{$name}" => ['isolation_level' => $isolation] + config("database.connections.{$this->default}")]);
            DB::purge($name);
            DB::connection($name)->statement("SET lock_timeout = '2s'");
        }
    };
    $this->on = function (string $connection, Closure $work): mixed {
        $before = DB::getDefaultConnection();
        DB::setDefaultConnection($connection);
        try {
            return $work();
        } finally {
            DB::setDefaultConnection($before);
        }
    };
    // What the first one gives, when $second happens at the first $event of $model.
    $this->during = function (string $model, string $event, Closure $second, Closure $first): mixed {
        $isOpen = true;
        $model::$event(function () use (&$isOpen, $second): void {
            if ($isOpen) {
                $isOpen = false;
                ($this->on)('wp23_second', $second);
            }
        });
        try {
            $answer = ($this->on)('wp23_first', $first);
        } finally {
            $model::flushEventListeners();
        }
        expect($isOpen)->toBeFalse('the second one never came');

        return $answer;
    };
    $this->open = fn (string $video = 'video', int $size = UPLOAD_RACE_FILM, string $by = 'staff'): HealthVideoUpload => app(OpenUpload::class)
        ->handle(User::query()->findOrFail($this->ids[$by]), $this->ids[$video], 'changeCompany', $size, 'mp4', array_fill_keys(VideoPromises::KEYS, true), VideoPromises::VERSION);
    $this->piece = fn (int $number, ?string $bytes = null, string $by = 'staff'): mixed => app(TakePiece::class)
        ->handle(User::query()->findOrFail($this->ids[$by]), $this->ids['video'], 'changeCompany', $number, hash('sha256', $bytes ?? uploadRaceBytes($number)), uploadRaceStream($bytes ?? uploadRaceBytes($number)));
    $this->complete = fn (): mixed => app(CompleteUpload::class)->handle(User::query()->findOrFail($this->ids['staff']), $this->ids['video'], 'changeCompany');
    $this->stop = fn (int $known): mixed => app(StopUpload::class)->handle(User::query()->findOrFail($this->ids['staff']), $this->ids['video'], 'changeCompany', $known);
    // As "another film" does it: the video is locked, then the upload ends.
    $this->end = fn (): mixed => DB::transaction(function (): void {
        DB::update('UPDATE health_videos SET updated_at = updated_at WHERE id = ?', [$this->ids['video']]);
        app(EndUpload::class)->ofVideo($this->ids['video']);
    });
    // An open upload of the small film, committed, with these pieces.
    $this->begun = fn (int ...$numbers): string => ($this->on)('wp23_second', function () use ($numbers): string {
        $upload = VideoFixtures::upload(HealthVideo::query()->findOrFail($this->ids['video']), UPLOAD_RACE_FILM, over: ['piece_bytes' => UPLOAD_RACE_PIECE]);
        foreach ($numbers as $number) {
            ($this->piece)($number);
        }

        return $upload->id;
    });
    $this->rows = fn (string $table): int => DB::connection('wp23_second')->table($table)->whereIn('video_id', [$this->ids['video'], $this->ids['second']])->count();
    $this->live = fn (): int => StoredFile::on('wp23_second')->whereNull('deleted_at')->where('object_key', 'like', 'film-pieces/%')->count();
});

afterEach(function (): void {
    foreach (['wp23_first', 'wp23_second'] as $name) {
        DB::connection($name)->rollBack(0);
    }
    ContentFixtures::removeObjects();
    $videos = [$this->ids['video'], $this->ids['second']];
    CommittedChild::rawChange('DELETE FROM health_video_upload_pieces WHERE upload_id IN (SELECT id FROM health_video_uploads WHERE video_id IN (?, ?))', $videos);
    // The public id of a video is random, so the marker does not find it.
    CommittedChild::rawChange('DELETE FROM health_videos WHERE id IN (?, ?)', $videos);
    CommittedChild::cleanUp($this->marker, $this->folder, array_keys(UPLOAD_RACE_SETTINGS));
    DB::purge('wp23_first');
    DB::purge('wp23_second');
});

function uploadRaceBytes(int $number): string
{
    $film = pack('N', 24).'ftypisom'.pack('N', 512).'isommp41'.str_repeat('0123456789abcdef', 200);

    return substr($film, ($number - 1) * UPLOAD_RACE_PIECE, $number === 3 ? 500 : UPLOAD_RACE_PIECE);
}

/** @return resource */
function uploadRaceStream(string $bytes)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

dataset('isolation levels', ['read committed', 'repeatable read']);

it('opens one upload when two tabs open the same film', function (string $isolation, string $colleague): void {
    ($this->connect)($isolation);
    $upload = ($this->during)(HealthVideo::class, 'retrieved', fn () => ($this->open)(), fn () => ($this->open)(by: $colleague));

    expect($upload->wasRecentlyCreated)->toBeFalse()
        ->and($upload->size_bytes)->toBe(UPLOAD_RACE_FILM)
        ->and(($this->rows)('health_video_uploads'))->toBe(1);
})->with('isolation levels')->with(['staff', 'colleague']);

it('refuses the second film when two tabs open two films for one video', function (string $isolation): void {
    ($this->connect)($isolation);
    expect(VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved',
        fn () => ($this->open)(size: 9000), fn () => ($this->open)())))->toBe('upload_running')
        ->and(($this->rows)('health_video_uploads'))->toBe(1);
})->with('isolation levels');

it('lets one person open one film, also with two videos at one moment', function (string $isolation): void {
    ($this->connect)($isolation);
    expect(VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved',
        fn () => ($this->open)('second'), fn () => ($this->open)())))->toBe('upload_running')
        ->and(($this->rows)('health_video_uploads'))->toBe(1);
})->with('isolation levels');

it('keeps one file when the same piece comes twice at one moment', function (string $isolation): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(1);
    ($this->during)(StoredFile::class, 'created', fn () => ($this->piece)(2), fn () => ($this->piece)(2));

    expect(DB::connection('wp23_second')->table('health_video_upload_pieces')->where('upload_id', $upload)->count())->toBe(2)
        ->and(($this->live)())->toBe(2);
})->with('isolation levels');

it('tells another film apart when both send the same number at one moment', function (string $isolation): void {
    ($this->connect)($isolation);
    ($this->begun)(1);
    expect(VideoFixtures::refusal(fn () => ($this->during)(StoredFile::class, 'created',
        fn () => ($this->piece)(2), fn () => ($this->piece)(2, str_repeat('z', UPLOAD_RACE_PIECE)))))->toBe('other_film')
        ->and(($this->live)())->toBe(2);
})->with('isolation levels');

it('keeps no file of a piece whose upload ended meanwhile', function (string $isolation, string $how): void {
    ($this->connect)($isolation);
    ($this->begun)(1);
    $second = $how === 'another film' ? $this->end : function (): void {
        DB::update("UPDATE health_video_uploads SET expires_at = now() - interval '1 second' WHERE video_id = ?", [$this->ids['video']]);
        app()->call([new EndOldUploadsJob, 'handle']);
    };
    expect(VideoFixtures::refusal(fn () => ($this->during)(StoredFile::class, 'created', $second, fn () => ($this->piece)(2))))->toBe($how === 'another film' ? 'upload_stopped' : 'upload_ended')
        ->and(($this->live)())->toBe($how === 'another film' ? 1 : 0);
})->with('isolation levels')->with(['another film', 'the clean-up']);

it('hands a film over or stops it, never both, when both come at one moment', function (string $isolation, string $first): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(1, 2, 3);
    $stop = fn (): mixed => ($this->stop)(UPLOAD_RACE_FILM);
    // Whoever comes in between is done first; the other one finds it so.
    $refusal = VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved',
        $first === 'stopped' ? $stop : $this->complete, $first === 'stopped' ? $this->complete : $stop));

    expect($refusal)->toBe($first === 'stopped' ? 'upload_stopped' : 'video_state_changed')
        ->and(DB::connection('wp23_second')->table('health_video_uploads')->where('id', $upload)->value('status'))->toBe($first === 'stopped' ? 'ended' : 'complete')
        ->and(($this->rows)('health_video_runs'))->toBe($first === 'stopped' ? 0 : 1);
})->with('isolation levels')->with(['stopped', 'whole']);

it('stops a film while a piece of it arrives: the piece is refused with the true reason, and its file goes', function (string $isolation, int ...$there): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(...$there);
    $next = count($there) + 1;
    expect(VideoFixtures::refusal(fn () => ($this->during)(StoredFile::class, 'created',
        fn () => ($this->stop)(count($there) * UPLOAD_RACE_PIECE), fn () => ($this->piece)($next))))->toBe('upload_stopped')
        ->and(($this->live)())->toBe(count($there))
        // Nothing had arrived: it never was, also for the number of the month.
        ->and(DB::connection('wp23_second')->table('health_video_uploads')->where('id', $upload)->value('status'))->toBe($there === [] ? null : 'ended');
})->with('isolation levels')->with([[], [1]]);

it('throws nothing away when a piece arrives a moment before the stop, and says how much is there', function (string $isolation, int ...$there): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(...$there);
    $next = count($there) + 1;
    expect(VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved',
        fn () => ($this->piece)($next), fn () => ($this->stop)(count($there) * UPLOAD_RACE_PIECE))))->toBe('more_has_arrived')
        ->and(($this->live)())->toBe($next)
        ->and(DB::connection('wp23_second')->table('health_video_uploads')->where('id', $upload)->value('status'))->toBe('open')
        ->and(DB::connection('wp23_second')->table('health_video_upload_pieces')->where('upload_id', $upload)->count())->toBe($next);
})->with('isolation levels')->with([[], [1]]);

it('keeps no file of a piece when a colleague took the upload over meanwhile', function (string $isolation): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(1);
    expect(VideoFixtures::refusal(fn () => ($this->during)(StoredFile::class, 'created',
        fn () => ($this->open)(by: 'colleague'), fn () => ($this->piece)(2))))->toBe('upload_of_somebody_else')
        ->and(($this->live)())->toBe(1)
        ->and(DB::connection('wp23_second')->table('health_video_upload_pieces')->where('upload_id', $upload)->pluck('number')->all())->toBe([1])
        ->and(DB::connection('wp23_second')->table('health_video_uploads')->where('id', $upload)->first(['user_id', 'status']))
        ->toEqual((object) ['user_id' => $this->ids['colleague'], 'status' => 'open']);
})->with('isolation levels');

it('hands no film over for the first person when a colleague took it over a moment before', function (string $isolation): void {
    ($this->connect)($isolation);
    ($this->begun)(1, 2, 3);
    expect(VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved',
        fn () => ($this->open)(by: 'colleague'), $this->complete)))->toBe('upload_of_somebody_else')
        ->and(($this->rows)('health_video_runs'))->toBe(0);
})->with('isolation levels');

it('makes one run when two tabs say that the film is whole', function (string $isolation): void {
    ($this->connect)($isolation);
    ($this->begun)(1, 2, 3);
    ($this->during)(HealthVideo::class, 'retrieved', $this->complete, $this->complete);

    expect(($this->rows)('health_video_runs'))->toBe(1)
        ->and(DB::connection('wp23_second')->table('audit_logs')->where('subject_id', $this->ids['video'])->where('action', 'video.film_arrived')->count())->toBe(1);
})->with('isolation levels');

it('makes no run for a film that was given up a moment before', function (string $isolation): void {
    ($this->connect)($isolation);
    ($this->begun)(1, 2, 3);
    expect(VideoFixtures::refusal(fn () => ($this->during)(HealthVideo::class, 'retrieved', $this->end, $this->complete)))->toBe('upload_stopped')
        ->and(($this->rows)('health_video_runs'))->toBe(0)
        ->and(DB::connection('wp23_second')->table('health_videos')->where('id', $this->ids['video'])->value('status'))->toBe('draft');
})->with('isolation levels');

it('lets "another film" wait until the film is handed over, and then finds a video at work', function (string $isolation): void {
    ($this->connect)($isolation);
    $upload = ($this->begun)(1, 2, 3);
    DB::connection('wp23_first')->beginTransaction();
    ($this->on)('wp23_first', $this->complete);
    expect(fn () => ($this->on)('wp23_second', $this->end))->toThrow(QueryException::class, 'lock timeout');
    DB::connection('wp23_first')->commit();

    expect(DB::connection('wp23_second')->table('health_video_uploads')->where('id', $upload)->value('status'))->toBe('complete')
        ->and(DB::connection('wp23_second')->table('health_videos')->where('id', $this->ids['video'])->value('status'))->toBe('processing');
})->with('isolation levels');

// ---- somebody else takes an upload over: one owner, with a promise of their own

/** @return array<string, mixed> the only upload of both videos */
function uploadRaceOwner(array $ids): array
{
    $uploads = DB::connection('wp23_second')->table('health_video_uploads')->whereIn('video_id', [$ids['video'], $ids['second']])->get();
    expect($uploads)->toHaveCount(1);
    $upload = (array) $uploads->sole();
    expect($upload['status'])->toBe('open')->and($upload['wording_version'])->toBe(VideoPromises::VERSION)->and($upload['promised_at'])->not->toBeNull();

    return $upload;
}

it('gives an upload that two colleagues take over at one moment to one of them, and counts it once', function (string $isolation): void {
    ($this->connect)($isolation);
    // Without a promise, as if its words were old: whoever goes on has to promise.
    ($this->begun)();
    ($this->during)(HealthVideo::class, 'retrieved', fn () => ($this->open)(by: 'third'), fn () => ($this->open)(by: 'colleague'));

    $owner = uploadRaceOwner($this->ids)['user_id'];
    expect($owner)->toBeIn([$this->ids['colleague'], $this->ids['third']]);

    // Both pages believe it is theirs. Only the owner sends; the statement of the published film is written from this row.
    $winner = $owner === $this->ids['third'] ? 'third' : 'colleague';
    $loser = $winner === 'third' ? 'colleague' : 'third';
    expect(VideoFixtures::refusal(fn () => ($this->on)('wp23_second', fn () => ($this->piece)(1, by: $loser))))->toBe('upload_of_somebody_else');
    ($this->on)('wp23_second', fn () => ($this->piece)(1, by: $winner));
    expect(uploadRaceOwner($this->ids)['user_id'])->toBe($owner);

    // The owner has one film on its way and may open no second one; the other two have none.
    expect(VideoFixtures::refusal(fn () => ($this->on)('wp23_second', fn () => ($this->open)('second', by: $winner))))->toBe('upload_running');
    ($this->on)('wp23_second', fn () => ($this->open)('second', by: $loser));
    expect(($this->rows)('health_video_uploads'))->toBe(2);
})->with('isolation levels');

it('asks a colleague to promise also when the first piece arrives in the middle, and the page then compares it', function (string $isolation): void {
    ($this->connect)($isolation);
    ($this->begun)();
    ($this->during)(HealthVideo::class, 'retrieved', fn () => ($this->piece)(1), fn () => ($this->open)(by: 'colleague'));

    $upload = uploadRaceOwner($this->ids);
    expect($upload['user_id'])->toBe($this->ids['colleague'])
        ->and(DB::connection('wp23_second')->table('health_video_upload_pieces')->where('upload_id', $upload['id'])->pluck('number')->all())->toBe([1])
        // From here on the first person sends nothing more into it.
        ->and(VideoFixtures::refusal(fn () => ($this->on)('wp23_second', fn () => ($this->piece)(2))))->toBe('upload_of_somebody_else');
})->with('isolation levels');
