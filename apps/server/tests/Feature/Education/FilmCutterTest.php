<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\FilmBoxes;
use App\Core\Files\Models\StoredFile;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoRun;
use App\Modules\Education\Settings\VersionsFitTheFolder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilmFixtures;
use Tests\Support\SignUpFixtures;
use Tests\Support\VideoFixtures;

/*
 * The real cutter (plan-WP-23 decisions 5 to 9): real films, good ones and hostile ones, through the jobs and the container of
 * infra/local/film-cutter, into the video and the store. Needs that container and its films, so it runs only through
 * `pwsh scripts/check-film-cutter.ps1`, which sets FILM_CUTTER_FOLDER and FILM_CUTTER_FILMS (made by test-films.sh).
 */

pest()->group('cutter');

beforeEach(function (): void {
    if (getenv('FILM_CUTTER_FOLDER') === false) {
        $this->markTestSkipped('Needs the film cutter: pwsh scripts/check-film-cutter.ps1');
    }
    $this->clock = VideoFixtures::boot();
    config(['core.films.folder' => getenv('FILM_CUTTER_FOLDER')]);
    Queue::fake();
    $this->doctor = VideoFixtures::doctor();
});

afterEach(fn () => FilmFixtures::removeObjects());

/** Sends the film on its way and looks every half second instead of every minute, until its run has an end. */
function filmCutterRun(string $name, ?HealthVideo $video = null): HealthVideo
{
    $video ??= VideoFixtures::withoutFilm(test()->doctor);
    $film = (string) file_get_contents(getenv('FILM_CUTTER_FILMS')."/{$name}");
    $run = FilmFixtures::whole($video, $film, piece: VideoFixtures::PIECE);
    filmCutterWait($run, fn (): bool => $run->ended_at !== null);

    return $video->refresh();
}

function filmCutterWait(HealthVideoRun $run, Closure $isSo): void
{
    $end = hrtime(true) + 420 * 1_000_000_000;
    do {
        // The signs of the cutter carry the real time.
        test()->clock->set(CarbonImmutable::createFromTimestampUTC((int) exec('date +%s')));
        FilmFixtures::minute();
        $run->refresh();
        if ($isSo()) {
            return;
        }
        usleep(500_000);
    } while (hrtime(true) < $end);
    throw new RuntimeException("The run is still {$run->status} after 7 minutes.");
}

/** The versions as PHP reads them. @return array<string, FilmBoxes> */
function filmCutterVersions(HealthVideo $video): array
{
    $versions = [];
    foreach ($video->renditions()->get() as $version) {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, app(FileStore::class)->read(StoredFile::query()->findOrFail($version->file_id)));
        $versions[$version->kind] = FilmBoxes::read($stream);
    }

    return $versions;
}

it('makes two versions and a cover of every film we take', function (string $name, array $standard, array $low, bool $hasSound): void {
    $video = filmCutterRun($name);
    expect([$video->status, $video->fail_code])->toBe(['ready', null]);

    $versions = filmCutterVersions($video);
    expect([$versions['standard']->width, $versions['standard']->height])->toBe($standard)
        ->and([$versions['low_data']->width, $versions['low_data']->height])->toBe($low)
        ->and([$versions['standard']->hasSound, $versions['low_data']->hasSound])->toBe([$hasSound, $hasSound])
        ->and($versions['standard']->keyGapMilliseconds)->toBeLessThanOrEqual(2000)
        ->and($versions['low_data']->keyGapMilliseconds)->toBeLessThanOrEqual(2000)
        ->and(FilmFixtures::filesOf($video))->toBe(['low_data' => 1, 'source' => 1, 'standard' => 1, 'video-covers' => 1]);
})->with([
    'a good film' => ['good.mp4', [1280, 720], [640, 360], true],
    'without sound' => ['silent.mp4', [1280, 720], [640, 360], false],
    'MOV' => ['film.mov', [1280, 720], [640, 360], true],
    'held upright' => ['upright.mp4', [720, 1280], [360, 640], true],
    'with MP3 sound' => ['mp3.mp4', [1280, 720], [640, 360], true],
    'smaller than our versions: never made larger' => ['small.mp4', [426, 240], [426, 240], true],
    'points that are not square' => ['wide-points.mp4', [1046, 576], [654, 360], true],
    'pictures that begin later than the sound' => ['late.mp4', [1280, 720], [640, 360], true],
    'two pictures a second' => ['slow.mp4', [1280, 720], [640, 360], true],
    'much wider than high: at most three times' => ['very-wide.mp4', [2160, 632], [1080, 316], false],
    'points eight times as wide as high' => ['stretched.mp4', [2160, 150], [1080, 74], false],
    '4K, HEVC in 10 bit, bright colours, upright' => ['bright.mp4', [720, 1280], [360, 640], false],
]);

/** How bright the cover is as a whole, 0 to 255; it is a picture of our clear version. */
function filmCutterBrightness(HealthVideo $video): float
{
    $picture = imagecreatefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($video->cover_file_id)));
    $sum = 0.0;
    for ($x = 0; $x < imagesx($picture); $x++) {
        for ($y = 0; $y < imagesy($picture); $y++) {
            $colour = imagecolorat($picture, $x, $y);
            $sum += 0.299 * ($colour >> 16 & 255) + 0.587 * ($colour >> 8 & 255) + 0.114 * ($colour & 255);
        }
    }

    return $sum / (imagesx($picture) * imagesy($picture));
}

/*
 * What a phone says about the light of its film (the screen, the brightest point, the room, Dolby Vision) helps to bring the colours to
 * normal and then ends: ffmpeg would write it into our versions too, and FilmBoxes takes nothing it does not know.
 * The numbers are what the cutter of a2fbe6e6 made, before it took the light out, its cover read with the right colours. PHP reads a cover
 * up to 0.9 brighter than ffmpeg, which measured them. Taken out too early, a film of 4,000 nits comes out 2.5 too bright.
 */
it('takes a film that says how bright it is, and its picture is as bright as before', function (string $name, float $brightness): void {
    $video = filmCutterRun($name);
    expect([$name, $video->status, $video->fail_code])->toBe([$name, 'ready', null])
        ->and(array_keys(filmCutterVersions($video)))->toEqualCanonicalizing(['standard', 'low_data'])
        ->and(filmCutterBrightness($video))->toEqualWithDelta($brightness, 1.0);
})->with([
    'HLG, says nothing' => ['hlg.mp4', 125.5],
    'PQ, says nothing' => ['pq.mp4', 126.5],
    'the screen' => ['light-mdcv.mp4', 125.0],
    'the brightest point' => ['light-clli.mp4', 125.0],
    'the light of the room' => ['light-amve.mp4', 125.5],
    'Dolby Vision, as a new iPhone' => ['light-dolby.mp4', 125.5],
    'all of it' => ['light-all.mp4', 125.0],
    'HDR10, said inside the pictures only' => ['light-inside.mp4', 125.0],
    'a film of ordinary colours' => ['light-ordinary.mp4', 155.1],
]);

it('gives the cover the colours of the film', function (): void {
    $video = filmCutterRun('colours.mp4');
    $picture = imagecreatefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($video->cover_file_id)));

    foreach ([4 => [0xC8, 0x32, 0x32], 12 => [0xD1, 0x9A, 0x6B]] as $sixteenth => $colour) {
        $seen = imagecolorat($picture, intdiv(imagesx($picture) * $sixteenth, 16), intdiv(imagesy($picture), 2));
        foreach ([$seen >> 16 & 255, $seen >> 8 & 255, $seen & 255] as $i => $part) {
            expect($part)->toEqualWithDelta($colour[$i], 8);
        }
    }
});

it('makes the largest version a setting allows, and believes it', function (): void {
    // At the real time, see below.
    $this->clock->set(CarbonImmutable::createFromTimestampUTC((int) exec('date +%s')));
    SignUpFixtures::setting('videos.standard_max_height', 1080);

    foreach (['hard-30-5.mp4' => [1920, 1080, 40], 'very-wide.mp4' => [3240, 948, 50]] as $name => $made) {
        $video = filmCutterRun($name);
        $standard = $video->status === 'ready' ? filmCutterVersions($video)['standard'] : null;
        expect([$name, $video->fail_code, $standard?->width, $standard?->height, $standard?->level])->toBe([$name, null, ...$made]);
    }
});

it('stays under the ceiling with films that are hard to make small, with a key picture every two seconds', function (string $name, int $seconds): void {
    $video = filmCutterRun($name);
    expect([$video->status, $video->fail_code])->toBe(['ready', null]);

    $versions = filmCutterVersions($video);
    expect($versions['standard']->bytes)->toBeLessThanOrEqual(VersionsFitTheFolder::ceilingBytes($seconds, 2500))
        ->and($versions['low_data']->bytes)->toBeLessThanOrEqual(VersionsFitTheFolder::ceilingBytes($seconds, 300))
        ->and($versions['standard']->keyGapMilliseconds)->toBeLessThanOrEqual(2000)
        ->and($versions['low_data']->keyGapMilliseconds)->toBeLessThanOrEqual(2000);
})->with([['hard-25-5.mp4', 5], ['hard-30-5.mp4', 5], ['hard-25-60.mp4', 60], ['hard-30-60.mp4', 60]]);

it('ends three broken films in a row with their reasons, and then makes a good one', function (): void {
    foreach (['noise.mp4' => 'not_a_film', 'breaks-off.mp4' => 'damaged', 'page.mp4' => 'not_a_film'] as $name => $code) {
        $video = filmCutterRun($name);
        expect([$name, $video->status, $video->fail_code])->toBe([$name, 'failed', $code])
            ->and(FilmFixtures::filesOf($video))->toBe(['source' => 1]);
    }

    expect(filmCutterRun('good.mp4')->status)->toBe('ready')
        ->and(HealthVideoRun::query()->max('tries'))->toBe(1);
});

it('refuses what we do not take, each with its reason', function (string $name, string $code): void {
    $video = filmCutterRun($name);

    expect([$video->status, $video->fail_code])->toBe(['failed', $code])
        ->and(FilmFixtures::filesOf($video))->toBe(['source' => 1]);
})->with([
    'a film without its index' => ['no-index.mp4', 'damaged'],
    'a playlist that names one of our files' => ['playlist.mp4', 'not_a_film'],
    'a list that names one of our files' => ['list.mp4', 'not_a_film'],
    'another kind of file' => ['web.mp4', 'not_a_film'],
    'sound only' => ['sound.mp4', 'not_a_film'],
    'pictures of a kind we do not take' => ['old-pictures.mp4', 'wrong_kind'],
    'sound of a kind we do not take' => ['odd-sound.mp4', 'wrong_kind'],
    'under five seconds' => ['short.mp4', 'too_short'],
    'pictures too large' => ['huge.mp4', 'too_heavy'],
    'nine tracks' => ['nine-tracks.mp4', 'too_heavy'],
]);

it('refuses a film that is longer than the setting, before it is cut', function (): void {
    // At the real time: a change of the time of boot() would not be in force yet when filmCutterWait() goes back to it.
    $this->clock->set(CarbonImmutable::createFromTimestampUTC((int) exec('date +%s')));
    SignUpFixtures::setting('videos.max_minutes', 1);

    expect(filmCutterRun('hard-30-60.mp4')->status)->toBe('ready');
    $video = filmCutterRun('long.mp4');
    expect([$video->status, $video->fail_code])->toBe(['failed', 'too_long']);
});

it('stops within seconds when staff give up, and makes the next film', function (): void {
    $video = VideoFixtures::withoutFilm($this->doctor);
    $run = FilmFixtures::whole($video, (string) file_get_contents(getenv('FILM_CUTTER_FILMS').'/hard-30-60.mp4'), piece: VideoFixtures::PIECE);
    filmCutterWait($run, fn (): bool => $run->seconds !== null);
    VideoFixtures::onAdmin('ML');
    VideoFixtures::send('POST', "/admin/videos/{$video->id}/run/give-up")->assertStatus(303);
    $began = hrtime(true);

    expect(filmCutterRun('good.mp4')->status)->toBe('ready')
        ->and($run->refresh()->fail_code)->toBe('given_up')
        ->and((hrtime(true) - $began) / 1e9)->toBeLessThan(90.0);
});

it('leaves nothing of the film before in the folder', function (): void {
    filmCutterRun('good.mp4');
    $end = hrtime(true) + 30 * 1_000_000_000;
    do {
        FilmFixtures::minute();
        usleep(500_000);
    } while (FilmFixtures::inFolder() !== [] && hrtime(true) < $end);

    expect(FilmFixtures::inFolder())->toBe([]);
});
