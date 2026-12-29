<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\Person;
use Carbon\CarbonImmutable;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

use function Aws\default_http_handler;

/*
 * FileStore::playLink() and play() (plan-WP-10 decision 24a): one piece of a video for anybody who holds a signed address,
 * and only while the caller's own rule says yes. Real Garage S3, test buckets only; every object is removed afterwards.
 * The storage requests are written down on their way out, so "reads only the asked bytes" is seen and not believed.
 */

const PLAY_MB = 1048576;

beforeEach(function (): void {
    $this->clock = TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);

    // Every request that reads an object, with its Range.
    $this->reads = new ArrayObject;
    $send = default_http_handler();
    config(['filesystems.disks.s3.http_handler' => function (RequestInterface $request, array $options) use ($send) {
        if ($request->getMethod() === 'GET') {
            $this->reads->append($request->getHeaderLine('Range'));
        }

        return $send($request, $options);
    }]);
    app()->forgetInstance(FileStore::class);

    $this->asked = new ArrayObject;
    $this->mayPlay = true;
    $answer = function (Request $request, string $file) {
        return app(FileStore::class)->play($request, $file, function (StoredFile $stored): mixed {
            $this->asked->append($stored->id);

            return $this->mayPlay;
        });
    };
    // Marked as a file of the website, the way the real route is: a refusal is then a plain answer, not a page.
    Route::get('/_kit/play/{file}', $answer)->middleware(SiteRobotsHeader::class)->name('kit.play');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    Videos::removeObjects();
});

function playStored(string $bytes, ?ObjectPath $path = null, string $mime = 'video/mp4'): StoredFile
{
    return app(FileStore::class)->storeGenerated($path ?? ObjectPath::healthVideoRendition((string) Str::uuid(), 'standard'), $bytes, $mime);
}

/** An address signed by hand, for a file playLink() would refuse. */
function playSigned(string $fileId, int $expires = 1_900_000_000): string
{
    return URL::temporarySignedRoute('kit.play', CarbonImmutable::createFromTimestamp($expires), ['file' => $fileId], absolute: false);
}

/** @param  array<string, string>  $headers */
function playPiece(string $address, ?string $range = 'bytes=0-1', array $headers = []): TestResponse
{
    return test()->get($address, [...($range === null ? [] : ['Range' => $range]), ...$headers]);
}

/**
 * The queries of $ask that name a file; the settings and the brand come from their caches in production.
 *
 * @return list<string>
 */
function playQueries(Closure $ask): array
{
    return array_values(array_filter(SiteFixtures::queries($ask), fn (string $sql): bool => ! str_contains($sql, 'setting')));
}

// ----- the address -----

it('signs an address of this site without a host, alive for the link time and the length of the video', function (): void {
    $file = playStored('0123456789');
    SiteFixtures::setting('files.url_minutes', 7);

    $address = app(FileStore::class)->playLink($file, 'kit.play', 180);
    parse_str((string) parse_url($address, PHP_URL_QUERY), $query);

    expect($address)->toStartWith("/_kit/play/{$file->id}?")
        ->and((int) $query['expires'])->toBe($this->clock->now()->getTimestamp() + 7 * 60 + 180)
        ->and(array_keys($query))->toEqualCanonicalizing(['expires', 'signature']);
});

it('plays under any host, because the address holds none', function (string $origin): void {
    $address = app(FileStore::class)->playLink(playStored('0123456789'), 'kit.play', 60);

    playPiece($origin.$address)->assertStatus(206);
})->with(['http://localhost', 'https://www.dorodi-site.test', 'http://192.168.0.7:8000']);

it('signs no address for a deleted file, for a bucket that is not only played, or for less than no time', function (): void {
    $files = app(FileStore::class);
    $file = playStored('0123456789');
    $picture = playStored('0123456789', ObjectPath::cmsImage(), 'image/png');
    $vault = playStored('0123456789', ObjectPath::vault(Person::factory()->create()->id), 'video/mp4');

    expect(fn () => $files->playLink($file, 'kit.play', -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $files->playLink($picture, 'kit.play', 60))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $files->playLink($vault, 'kit.play', 60))->toThrow(InvalidArgumentException::class);
    $files->delete($file);
    expect(fn () => $files->playLink($file, 'kit.play', 60))->toThrow(FileUnavailable::class);
});

// ----- the bytes -----

it('gives exactly the bytes asked for and reads no others from storage', function (string $range, int $first, int $length): void {
    $bytes = Videos::bytes(2_500_000);
    $address = app(FileStore::class)->playLink(playStored($bytes), 'kit.play', 60);

    $piece = playPiece($address, $range)->assertStatus(206);

    $last = $first + $length - 1;
    expect(strlen((string) $piece->getContent()))->toBe($length)
        ->and($piece->getContent() === substr($bytes, $first, $length))->toBeTrue()
        ->and($piece->headers->get('Content-Length'))->toBe((string) $length)
        ->and($piece->headers->get('Content-Range'))->toBe("bytes {$first}-{$last}/2500000")
        ->and($piece->headers->has('Content-Encoding'))->toBeFalse()
        // The storage was asked once, for this piece: a piece from the end does not read the start.
        ->and($this->reads->getArrayCopy())->toBe(["bytes={$first}-{$last}"]);
})->with([
    'the first two bytes, as Safari asks first' => ['bytes=0-1', 0, 2],
    'from the start, at most 1 MB' => ['bytes=0-', 0, PLAY_MB],
    'more than 1 MB asked for' => ['bytes=100-2400000', 100, PLAY_MB],
    'a middle' => ['bytes=1200000-1299999', 1_200_000, 100_000],
    'the last byte' => ['bytes=2499999-2499999', 2_499_999, 1],
    'an end past the file' => ['bytes=2499000-9999999', 2_499_000, 1000],
    'the last bytes' => ['bytes=-500', 2_499_500, 500],
]);

it('gives the whole of a real clip, piece after piece, the way a browser asks', function (): void {
    $clip = (string) file_get_contents(base_path(Videos::CLIP_STANDARD));
    $size = strlen($clip);
    $address = app(FileStore::class)->playLink(playStored($clip), 'kit.play', 180);

    $got = '';
    $pieces = 0;
    while (strlen($got) < $size && $pieces < 100) {
        $piece = playPiece($address, 'bytes='.strlen($got).'-')->assertStatus(206);
        expect(strlen((string) $piece->getContent()))->toBeLessThanOrEqual(PLAY_MB);
        $got .= $piece->getContent();
        $pieces++;
    }

    expect($size)->toBeGreaterThanOrEqual(8 * PLAY_MB)
        ->and($pieces)->toBe((int) ceil($size / PLAY_MB))
        ->and(hash('sha256', $got))->toBe(hash('sha256', $clip));
});

it('sends the headers of the plan, no cookie and nothing a cache may keep', function (): void {
    $piece = playPiece(app(FileStore::class)->playLink(playStored('0123456789'), 'kit.play', 60), 'bytes=2-4')->assertStatus(206);

    expect($piece->getContent())->toBe('234')
        ->and($piece->headers->get('Content-Type'))->toBe('video/mp4')
        ->and($piece->headers->get('Accept-Ranges'))->toBe('bytes')
        ->and($piece->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($piece->headers->get('Content-Disposition'))->toBe('inline')
        ->and($piece->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($piece->headers->get('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($piece->headers->get('Cross-Origin-Resource-Policy'))->toBe('same-origin')
        ->and($piece->headers->getCookies())->toBe([]);
});

it('answers 416 with the size of the file to a start past the end, to several pieces and to nonsense, and reads nothing', function (string $range): void {
    $address = app(FileStore::class)->playLink(playStored('0123456789'), 'kit.play', 60);

    $answer = playPiece($address, $range)->assertStatus(416);

    expect($answer->headers->get('Content-Range'))->toBe('bytes */10')
        ->and((string) $answer->getContent())->not->toContain('0123')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->reads->getArrayCopy())->toBe([]);
})->with(['bytes=10-', 'bytes=11-12', 'bytes=0-1,3-4', 'bytes=-0', 'bytes=5-4', 'bytes=x', 'items=0-1']);

it('never gives the whole file: no Range is 400, a HEAD too, and nothing is read', function (string $method): void {
    $address = app(FileStore::class)->playLink(playStored('0123456789'), 'kit.play', 60);

    // RFC 9110, 14.2: a Range counts on GET only.
    $answer = $this->call($method, $address, server: $method === 'HEAD' ? ['HTTP_RANGE' => 'bytes=0-1'] : []);

    expect($answer->getStatusCode())->toBe(400)
        ->and((string) $answer->getContent())->not->toContain('0123')
        ->and((string) $answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($this->reads->getArrayCopy())->toBe([]);
})->with(['GET', 'HEAD']);

it('says so when the object is gone from storage or shorter than its row, never a wrong piece', function (Closure $break): void {
    $file = playStored('0123456789');
    $address = app(FileStore::class)->playLink($file, 'kit.play', 60);
    $break($file);

    $this->withoutExceptionHandling();
    expect(fn () => playPiece($address, 'bytes=5-9'))->toThrow(FileUnavailable::class);
})->with([
    'gone' => [function (StoredFile $file): void {
        Storage::build(['bucket' => $file->bucket->s3Name()] + config('filesystems.disks.s3'))->delete($file->object_key);
    }],
    'shorter' => [function (StoredFile $file): void {
        Storage::build(['bucket' => $file->bucket->s3Name()] + config('filesystems.disks.s3'))->put($file->object_key, '0123456');
    }],
]);

// ----- who may not -----

it('refuses a changed, foreign or used-up address with the same 403, known file or not, and asks the database nothing', function (Closure $change): void {
    $file = playStored('0123456789');
    $unknown = (string) Str::uuid();
    $answers = [];

    foreach ([$file->id, $unknown] as $id) {
        $address = $change(playSigned($id, $this->clock->now()->getTimestamp() + 60), $id);
        $queries = playQueries(function () use (&$answers, $address): void {
            $answers[] = playPiece($address);
        });
        expect($queries)->toBe([]);
    }

    expect($answers[0]->getStatusCode())->toBe(403)
        ->and($answers[1]->getStatusCode())->toBe(403)
        ->and($answers[0]->getContent())->toBe($answers[1]->getContent())
        ->and($this->reads->getArrayCopy())->toBe([])
        ->and($this->asked->getArrayCopy())->toBe([]);
})->with([
    'a later end' => [fn (string $address): string => (string) preg_replace('/expires=\d+/', 'expires=1999999999', $address)],
    'another file' => [fn (string $address, string $id): string => str_replace($id, (string) Str::uuid(), $address)],
    'one more parameter' => [fn (string $address): string => $address.'&x=1'],
    'no signature' => [fn (string $address): string => (string) preg_replace('/&signature=.*/', '', $address)],
    'no end' => [fn (string $address): string => (string) preg_replace('/expires=\d+&/', '', $address)],
    'a signature as a list' => [fn (string $address): string => str_replace('signature=', 'signature[]=', $address)],
    'nothing signed' => [fn (string $address): string => (string) strtok($address, '?')],
    'signed for the full address' => [fn (string $address, string $id): string => URL::temporarySignedRoute('kit.play', CarbonImmutable::createFromTimestamp(1_900_000_000), ['file' => $id])],
    'its end has passed' => [function (string $address): string {
        test()->clock->advance('61 seconds');

        return $address;
    }],
]);

it('plays to the last second of the address and no longer', function (): void {
    $address = playSigned(playStored('0123456789')->id, $this->clock->now()->getTimestamp() + 60);

    $this->clock->advance('60 seconds');
    playPiece($address)->assertStatus(206);
    $this->clock->advance('1 second');
    playPiece($address)->assertForbidden();
});

it('refuses to play inside another site before anything is read', function (): void {
    $address = playSigned(playStored('0123456789')->id);

    $queries = playQueries(fn () => playPiece($address, headers: ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden());
    expect($queries)->toBe([])->and($this->reads->getArrayCopy())->toBe([]);

    foreach (['same-origin', 'same-site', 'none'] as $from) {
        playPiece($address, headers: ['Sec-Fetch-Site' => $from])->assertStatus(206);
    }
    playPiece($address)->assertStatus(206);
});

it('asks the rule of the caller at every piece and takes nothing but true', function (): void {
    $file = playStored('0123456789');
    $address = playSigned($file->id);
    playPiece($address)->assertStatus(206);
    playPiece($address, 'bytes=2-3')->assertStatus(206);
    expect($this->asked->getArrayCopy())->toBe([$file->id, $file->id]);
    $this->reads->exchangeArray([]);

    foreach ([false, 1, 'yes', null] as $no) {
        $this->mayPlay = $no;
        playPiece($address)->assertNotFound();
        // Without a Range as well: a video that was stopped says 404, not what is wrong with the request.
        playPiece($address, null)->assertNotFound();
    }
    expect($this->reads->getArrayCopy())->toBe([]);
});

it('gives a file of another bucket, a deleted and an unknown one the same 404, whatever the caller says', function (Closure $make): void {
    $unknown = playPiece(playSigned((string) Str::uuid()))->assertNotFound();
    $id = $make();
    $this->reads->exchangeArray([]);

    $answer = playPiece(playSigned($id))->assertNotFound();

    expect($answer->getContent())->toBe($unknown->getContent())
        ->and($this->asked->getArrayCopy())->toBe([])
        ->and($this->reads->getArrayCopy())->toBe([]);
})->with([
    'a health file of a person' => [fn (): string => playStored('0123456789', ObjectPath::vault(Person::factory()->create()->id))->id],
    'an export' => [fn (): string => playStored('0123456789', ObjectPath::export((string) Str::uuid()))->id],
    'a prescription' => [fn (): string => playStored('0123456789', ObjectPath::prescription((string) Str::uuid(), 1))->id],
    'an upload that waits' => [fn (): string => playStored('0123456789', ObjectPath::staging((string) Str::uuid(), (string) Str::uuid()))->id],
    'a website picture' => [fn (): string => playStored('0123456789', ObjectPath::cmsImage())->id],
    'a deleted video' => [function (): string {
        $file = playStored('0123456789');
        app(FileStore::class)->delete($file);

        return $file->id;
    }],
]);

it('gives a video file a random id, because its address is public (lead decision T9)', function (): void {
    expect(playStored('0123456789')->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab]/');
});

it('reads the file row once and nothing else of its own', function (): void {
    $address = playSigned(playStored('0123456789')->id);

    $queries = playQueries(fn () => playPiece($address)->assertStatus(206));

    expect($queries)->toHaveCount(1)->and($queries[0])->toContain('"files"');
});
