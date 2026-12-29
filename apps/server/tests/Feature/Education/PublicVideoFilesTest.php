<?php

declare(strict_types=1);

use App\Core\Files\FileRefused;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Modules\Accounts\Models\Person;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Models\HealthVideo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The two addresses of a public video anybody may open (plan-WP-10 decisions 24a and 24b): its bytes, GET
 * /media/videos/{file}, and its cover, GET /media/video-covers/{video}/{width}. How a piece is cut and what an address must
 * look like is FileStorePlayTest; here it is about WHICH file. Real Garage S3, test buckets only.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

afterEach(function (): void {
    Videos::removeObjects();
});

/** A good signature for any file, so that only the rule of the video can say no. */
function videoFileAddress(string $fileId): string
{
    return URL::temporarySignedRoute('public.video.play', CarbonImmutable::createFromTimestamp(1_900_000_000), ['file' => $fileId], absolute: false);
}

function videoFilePiece(string $address, array $headers = []): TestResponse
{
    return test()->get($address, ['Range' => 'bytes=0-1', ...$headers]);
}

/** Noise, which no copy can press small. */
function videoFileNoise(): string
{
    mt_srand(20261223);
    $tile = imagecreatetruecolor(128, 128);
    for ($y = 0; $y < 128; $y++) {
        for ($x = 0; $x < 128; $x++) {
            imagesetpixel($tile, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }
    $picture = imagecreatetruecolor(1280, 720);
    imagesettile($picture, $tile);
    imagefilledrectangle($picture, 0, 0, 1279, 719, IMG_COLOR_TILED);
    ob_start();
    imagepng($picture);

    return (string) ob_get_clean();
}

/** A drawn picture of this size, as PNG or JPEG bytes. */
function videoFilePicture(int $width = 1280, int $height = 720, string $type = 'png'): string
{
    $picture = imagecreatetruecolor($width, $height);
    imagefilledrectangle($picture, 0, 0, $width, $height, (int) imagecolorallocate($picture, 14, 124, 116));
    imagefilledellipse($picture, intdiv($width, 2), intdiv($height, 2), 200, 200, (int) imagecolorallocate($picture, 255, 255, 255));
    ob_start();
    $type === 'png' ? imagepng($picture) : imagejpeg($picture);

    return (string) ob_get_clean();
}

function videoFileCover(HealthVideo $video): StoredFile
{
    $cover = app(StoreVideoCover::class)->handle($video->id, videoFilePicture(), SystemActor::ID);
    $video->update(['cover_file_id' => $cover->id]);

    return $cover;
}

/** @return list<string> */
function videoFileReads(Closure $ask): array
{
    return array_values(array_filter(SiteFixtures::queries($ask), fn (string $sql): bool => preg_match('/\b(files|health_\w+)\b/', $sql) === 1));
}

// ----- the bytes -----

it('plays both streams of a public video, with no session, no cookie and closed to search engines', function (): void {
    $video = Videos::stored('standard-bytes', 'low-bytes');

    $standard = videoFilePiece(videoFileAddress(Videos::fileIdOf($video)))->assertStatus(206);
    $low = videoFilePiece(videoFileAddress(Videos::fileIdOf($video, 'low_data')))->assertStatus(206);

    expect([$standard->getContent(), $low->getContent()])->toBe(['st', 'lo'])
        ->and($standard->headers->get('Content-Range'))->toBe('bytes 0-1/14')
        ->and($standard->headers->get('Content-Type'))->toBe('video/mp4')
        ->and($standard->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($standard->headers->getCookies())->toBe([])
        ->and(app('session')->driver()->isStarted())->toBeFalse();
});

it('stops at the next piece when the video may not show any more, whatever the address still allows', function (Closure $stop): void {
    $video = Videos::stored('standard-bytes', 'low-bytes');
    $address = videoFileAddress(Videos::fileIdOf($video));
    videoFilePiece($address)->assertStatus(206);

    $stop($video);

    $answer = videoFilePiece($address)->assertNotFound();
    expect($answer->getContent())->toBe(videoFilePiece(videoFileAddress((string) Str::uuid()))->assertNotFound()->getContent())
        ->and((string) $answer->headers->get('Cache-Control'))->not->toContain('public');
})->with([
    'made private' => [Videos::makePrivate(...)],
    'taken off' => [Videos::takeOff(...)],
    'videos switched off' => [fn () => SiteFixtures::setting('videos.enabled', false)],
    'the file deleted' => [fn (HealthVideo $video) => app(FileStore::class)->delete(StoredFile::query()->findOrFail(Videos::fileIdOf($video)))],
]);

it('never gives a guest a file that is no public stream, with the best of signatures', function (Closure $make): void {
    $fileId = $make();

    videoFilePiece(videoFileAddress($fileId))->assertNotFound();
})->with([
    'the source of a public video' => [function (): string {
        $id = (string) Str::uuid7();
        $source = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoSource($id), 'source-bytes', 'video/mp4');
        $video = Videos::draft(['id' => $id, 'source_file_id' => $source->id]);
        Videos::rendition($video, 'standard', Videos::file());
        Videos::rendition($video, 'low_data', Videos::file());
        Videos::publish($video);
        DB::table('health_videos')->where('id', $video->id)->update(['is_public' => true]);

        return $source->id;
    }],
    'the recording of a consultation' => [function (): string {
        $id = fn (): string => (string) Str::uuid();

        return app(FileStore::class)->storeGenerated(ObjectPath::recordingTrack($id(), $id(), $id(), 'video', 'EG_1', 'mp4'), 'recording', 'video/mp4')->id;
    }],
    'a health file of a person' => [fn (): string => app(FileStore::class)
        ->storeGenerated(ObjectPath::vault(Person::factory()->create()->id), 'vault', 'video/mp4')->id],
    'a stream of a private video' => [function (): string {
        $video = Videos::stored('standard-bytes', 'low-bytes');
        Videos::makePrivate($video);

        return Videos::fileIdOf($video);
    }],
]);

it('refuses a bad address with 403 before the database is asked, and another site as well', function (): void {
    $video = Videos::stored('standard-bytes', 'low-bytes');
    $address = videoFileAddress(Videos::fileIdOf($video));

    expect(videoFileReads(fn () => videoFilePiece($address.'&x=1')->assertForbidden()))->toBe([])
        ->and(videoFileReads(fn () => videoFilePiece($address, ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden()))->toBe([]);
});

it('needs at most three reads for a piece and writes no event', function (): void {
    $video = Videos::stored('standard-bytes', 'low-bytes');
    $address = videoFileAddress(Videos::fileIdOf($video));

    $queries = videoFileReads(fn () => videoFilePiece($address)->assertStatus(206));

    expect(count($queries))->toBeLessThanOrEqual(3)
        ->and(array_filter($queries, fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)/i', $sql) === 1))->toBe([])
        ->and(DB::table('health_video_events')->count())->toBe(0)
        ->and($video->refresh()->play_count)->toBe(0);
});

it('counts the pieces of one address on the internet and says when to come back', function (): void {
    SiteFixtures::setting('rate_limits.site_video', [2, 1]);
    $address = videoFileAddress(Videos::fileIdOf(Videos::stored('standard-bytes', 'low-bytes')));
    $from = fn (string $ip): TestResponse => $this->call('GET', $address, server: ['REMOTE_ADDR' => $ip, 'HTTP_RANGE' => 'bytes=0-1']);

    $from('203.0.113.7')->assertStatus(206);
    $from('203.0.113.7')->assertStatus(206);
    $refused = $from('203.0.113.7')->assertStatus(429);

    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($refused->headers->getCookies())->toBe([]);
    $from('198.51.100.9')->assertStatus(206);
    // The pieces spend no page view and no picture.
    $this->get('/bn', ['REMOTE_ADDR' => '203.0.113.7'])->assertHeader('X-RateLimit-Remaining', '299');
});

it('counts no request whose address nobody signed, so it spends nothing of the others behind the same address', function (): void {
    SiteFixtures::setting('rate_limits.site_video', [2, 1]);
    $address = videoFileAddress(Videos::fileIdOf(Videos::stored('standard-bytes', 'low-bytes')));
    $bad = [
        (string) strtok($address, '?'), $address.'&x=1', '/media/videos/'.Str::uuid(),
        (string) preg_replace('/expires=\d+/', 'expires=1700000000', $address),
        URL::temporarySignedRoute('public.video.play', CarbonImmutable::createFromTimestamp(1_700_000_000), ['file' => (string) Str::uuid()], absolute: false),
    ];

    foreach ($bad as $one) {
        $refused = videoFilePiece($one)->assertForbidden();
        expect($refused->headers->has('X-RateLimit-Remaining'))->toBeFalse()
            ->and($refused->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow');
    }
    videoFilePiece($address)->assertStatus(206)->assertHeader('X-RateLimit-Remaining', '1');
    videoFilePiece($address)->assertStatus(206);

    videoFilePiece($address)->assertStatus(429);
    videoFilePiece($bad[0])->assertForbidden();
});

// ----- the cover -----

it('stores a cover with its small copies, and leaves it to the caller to put it on the video', function (string $type): void {
    $video = Videos::public();

    $cover = app(StoreVideoCover::class)->handle($video->id, videoFilePicture(type: $type), SystemActor::ID);

    $copies = DB::table('files')->where('object_key', 'like', "video-cover-variants/{$cover->id}/%")->orderBy('object_key')->get();
    expect($video->refresh()->cover_file_id)->toBeNull()
        ->and($cover->object_key)->toBe("video-covers/{$video->id}/{$cover->id}")
        ->and($cover->bucket->value)->toBe('public-media')
        ->and($copies->pluck('object_key')->all())->toBe(["video-cover-variants/{$cover->id}/w480", "video-cover-variants/{$cover->id}/w960"])
        ->and($copies->pluck('mime')->unique()->all())->toBe(['image/webp'])
        ->and($copies->max('size_bytes'))->toBeLessThanOrEqual(150 * 1024);
})->with(['png', 'jpeg']);

it('stores no cover from bytes that are no picture, and leaves the video as it was', function (): void {
    $video = Videos::public();

    expect(fn () => app(StoreVideoCover::class)->handle($video->id, '<svg onload="alert(1)"/>', SystemActor::ID))->toThrow(FileRefused::class)
        ->and($video->refresh()->cover_file_id)->toBeNull()
        ->and(DB::table('files')->where('bucket', 'public-media')->count())->toBe(0);
});

it('leaves a copy out that cannot be small enough', function (): void {
    $noise = videoFileNoise();
    // Width => bytes of the copies made while a copy may have this many KB.
    $copies = function (int $kb) use ($noise): array {
        SiteFixtures::setting('low_data.image_max_kb', $kb);
        $cover = app(StoreVideoCover::class)->handle(Videos::public()->id, $noise, SystemActor::ID);

        return DB::table('files')->where('object_key', 'like', "video-cover-variants/{$cover->id}/%")->orderBy('object_key')->get()
            ->mapWithKeys(fn (object $copy): array => [(int) substr((string) strrchr($copy->object_key, 'w'), 1) => (int) $copy->size_bytes])->all();
    };

    $all = $copies(10_000);
    // Room for the small one as it is, never for one four times as large.
    $kb = (int) ceil($all[480] / 1024);

    expect(array_keys($all))->toBe([480, 960])
        ->and($all[960])->toBeGreaterThan($kb * 1024)
        ->and($copies($kb))->toBe([480 => $all[480]]);
});

it('shows the cover of a public video in each width it has, for a day', function (string $width): void {
    $video = Videos::public();
    $cover = videoFileCover($video);

    $answer = $this->get("/media/video-covers/{$video->id}/{$width}")->assertOk();
    $size = getimagesizefromstring($answer->streamedContent());

    expect([$size[0], $size['mime']])->toBe([(int) $width, 'image/webp'])
        ->and($answer->headers->get('Cache-Control'))->toBe('max-age=86400, public')
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->getCookies())->toBe([])
        // The address names the video; the file behind it stays unnamed.
        ->and(json_encode($answer->headers->all()))->not->toContain($cover->id);
})->with(['480', '960']);

it('gives the same 404 for every cover that may not show', function (Closure $address): void {
    $unknown = $this->get('/media/video-covers/'.Str::uuid().'/480')->assertNotFound();

    $answer = $this->get($address())->assertNotFound();

    expect($answer->getContent())->toBe($unknown->getContent());
})->with(function (): array {
    $shown = function (Closure $change, string $width = '480'): string {
        $video = Videos::public();
        $cover = videoFileCover($video);
        $change($video, $cover);

        return "/media/video-covers/{$video->id}/{$width}";
    };

    return [
        'private' => [fn (): string => $shown(Videos::makePrivate(...))],
        'taken off' => [fn (): string => $shown(Videos::takeOff(...))],
        'videos switched off' => [fn (): string => $shown(fn () => SiteFixtures::setting('videos.enabled', false))],
        'a width without a copy' => [fn (): string => $shown(fn () => null, '481')],
        'a width with a leading zero' => [fn (): string => $shown(fn () => null, '0480')],
        'a deleted copy' => [fn (): string => $shown(fn (HealthVideo $video, StoredFile $cover) => DB::table('files')
            ->where('object_key', "video-cover-variants/{$cover->id}/w480")->update(['deleted_at' => '2027-01-14 05:00:00+00']))],
        'no cover at all' => [fn (): string => '/media/video-covers/'.Videos::public()->id.'/480'],
    ];
});

it('makes no website picture of a cover or its copy: /media/{file} knows neither', function (): void {
    $cover = videoFileCover(Videos::public());
    $copy = (string) DB::table('files')->where('object_key', "video-cover-variants/{$cover->id}/w480")->value('id');

    foreach ([$cover->id, $copy] as $id) {
        $this->get("/media/{$id}")->assertNotFound();
        $this->get("/media/{$id}/480")->assertNotFound();
    }
});
