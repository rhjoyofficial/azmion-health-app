<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\FileStore;
use App\Core\Files\FileUnavailable;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Time\TestClock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Tests\Support\SiteFixturesVideos as Videos;

use function Aws\default_http_handler;

/*
 * A recording in the storage (plan-WP-16 decisions 27 and 28): Garage locks nothing, so what we write there is sealed in pieces of
 * 1 MB, and playing opens only the pieces it needs. Real Garage, test buckets only.
 */

const SEALED_STEP = 1048576;

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->reads = new ArrayObject;
    $send = default_http_handler();
    config(['filesystems.disks.s3.http_handler' => function (RequestInterface $request, array $options) use ($send) {
        if ($request->getMethod() === 'GET') {
            $this->reads->append($request->getHeaderLine('Range'));
        }

        return $send($request, $options);
    }]);
    app()->forgetInstance(FileStore::class);
    Route::get('/_kit/sealed/{file}', fn (Request $request, string $file) => app(FileStore::class)->play($request, $file, fn (): bool => true))
        ->middleware(SiteRobotsHeader::class)->name('kit.sealed');
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    Videos::removeObjects();
});

function sealedDisk(StoredFile $file): Filesystem
{
    return Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => true] + config('filesystems.disks.s3'));
}

function sealedTrack(string $bytes): StoredFile
{
    $path = ObjectPath::recordingTrack((string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7(), 'audio', 'EG_'.Str::random(12), 'ogg');

    return app(FileStore::class)->storeGenerated($path, $bytes, 'audio/ogg');
}

function sealedPlay(StoredFile $file, string $range): TestResponse
{
    return test()->get(app(FileStore::class)->playLink($file, 'kit.sealed', 60), ['Range' => $range]);
}

it('keeps a recording sealed in the storage, with a key of its own, and gives it back whole', function (): void {
    $plain = 'OggS'.str_repeat('OpusHead ', 200_000);
    $file = sealedTrack($plain);
    $second = sealedTrack($plain);
    $raw = (string) sealedDisk($file)->get($file->object_key);

    expect($file->encryption)->toBe(Encryption::Pieces)
        ->and($file->size_bytes)->toBe(strlen($plain))
        ->and($file->sha256)->toBe(hash('sha256', $plain))
        ->and($file->wrapped_data_key)->not->toBeNull()
        ->and($file->wrapped_data_key === $second->wrapped_data_key)->toBeFalse()
        ->and(str_contains($raw, 'OpusHead'))->toBeFalse()
        ->and(str_contains($raw, 'OggS'))->toBeFalse()
        ->and(app(FileStore::class)->read($file) === $plain)->toBeTrue();
});

it('plays a piece of a sealed recording and reads only the sealed pieces under it', function (string $range, int $first, int $length, string $read): void {
    $plain = Videos::bytes(2_500_000);
    $file = sealedTrack($plain);
    $this->reads->exchangeArray([]);

    $answer = sealedPlay($file, $range)->assertStatus(206);

    expect($answer->getContent() === substr($plain, $first, $length))->toBeTrue()
        ->and($answer->headers->get('Content-Length'))->toBe((string) $length)
        ->and($answer->headers->get('Content-Range'))->toBe('bytes '.$first.'-'.($first + $length - 1).'/2500000')
        ->and($answer->headers->get('Content-Type'))->toBe('audio/ogg')
        ->and($this->reads->getArrayCopy())->toBe([$read]);
})->with([
    'the first two bytes' => ['bytes=0-1', 0, 2, 'bytes=4-'.(4 + SEALED_STEP + 40 - 1)],
    'the last byte' => ['bytes=2499999-', 2_499_999, 1, 'bytes='.(4 + 2 * (SEALED_STEP + 40)).'-'.(4 + 2_500_000 + 3 * 40 - 1)],
    '1 MB over an edge' => ['bytes=500000-', 500_000, SEALED_STEP, 'bytes=4-'.(4 + 2 * (SEALED_STEP + 40) - 1)],
]);

it('gives no byte of a piece somebody changed in the storage, and the other pieces still play', function (): void {
    $file = sealedTrack(Videos::bytes(2_500_000));
    $raw = (string) sealedDisk($file)->get($file->object_key);
    sealedDisk($file)->put($file->object_key, substr_replace($raw, chr(ord($raw[SEALED_STEP + 5000]) ^ 1), SEALED_STEP + 5000, 1));

    sealedPlay($file, 'bytes=0-9')->assertStatus(206);
    $this->withoutExceptionHandling();
    expect(fn () => sealedPlay($file, 'bytes=1100000-1100009'))->toThrow(FileUnavailable::class)
        ->and(fn () => app(FileStore::class)->read($file))->toThrow(FileUnavailable::class);
});

it('does not play a recording with the key or the object of another one', function (): void {
    $file = sealedTrack(Videos::bytes(3000));
    $other = sealedTrack(Videos::bytes(3000));
    sealedDisk($file)->put($file->object_key, (string) sealedDisk($other)->get($other->object_key));
    DB::table('files')->where('id', $file->id)->update(['wrapped_data_key' => $other->wrapped_data_key]);

    $this->withoutExceptionHandling();
    expect(fn () => sealedPlay($file, 'bytes=0-9'))->toThrow(FileUnavailable::class);
});

it('still reads and plays what was stored before sealing began', function (): void {
    $file = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoRendition((string) Str::uuid(), 'standard'), '0123456789', 'video/mp4');

    expect($file->encryption)->toBe(Encryption::Bucket)
        ->and($file->bucket)->toBe(Bucket::HealthVideos)
        ->and(sealedPlay($file, 'bytes=2-4')->assertStatus(206)->getContent())->toBe('234');
});
