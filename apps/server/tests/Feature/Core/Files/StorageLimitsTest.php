<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Http\Middleware\SiteRobotsHeader;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\SettingDefinitionSeeder;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as StorageAnswer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Tests\Support\SiteFixturesVideos as Videos;

use function Aws\default_http_handler;

/*
 * What anybody may read, a piece of a video or a public picture, never waits for the storage without an end: a dead storage
 * must not hold the workers every page of the product needs (review of plan-WP-10 group V, M2). The S3 client itself waits
 * for ever and tries three times more. Private files have no such limit: a long recording may take its time.
 */

/** A server of its own that takes every call, answers none, and says at the end how many there were. Gone after 8 seconds. */
const STORAGE_LIMITS_SILENT = <<<'PHP'
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo stream_socket_get_name($server, false), "\n";
    stream_set_blocking(STDIN, false);
    $held = [];
    $end = microtime(true) + 8;
    while (microtime(true) < $end && fgets(STDIN) === false) {
        $call = @stream_socket_accept($server, 0.1);
        if ($call !== false) {
            $held[] = $call;
        }
    }
    echo count($held), "\n";
    PHP;

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    config(['core.files.public_read' => ['connect_seconds' => 1, 'total_seconds' => 2]]);
    $this->storage = config('filesystems.disks.s3');

    Route::get('/_kit/limits/play/{file}', fn (Request $request, string $file) => app(FileStore::class)->play($request, $file, fn (): bool => true))
        ->middleware(SiteRobotsHeader::class)->name('kit.limits.play');
    Route::get('/_kit/limits/picture/{file}', fn (Request $request, string $file) => app(FileStore::class)
        ->servePublic($request, StoredFile::query()->findOrFail($file), fn (): bool => true, 86400))->middleware(SiteRobotsHeader::class);
    Route::getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    storageLimitsUse($this->storage);
    Videos::removeObjects();
});

/** The storage is reached like this from now on. */
function storageLimitsUse(array $disk): void
{
    config(['filesystems.disks.s3' => $disk]);
    app()->forgetInstance(FileStore::class);
}

/** The address of a stored video piece or picture. */
function storageLimitsAddress(string $kind): string
{
    $files = app(FileStore::class);

    return $kind === 'a piece of a video'
        ? $files->playLink($files->storeGenerated(ObjectPath::healthVideoRendition((string) Str::uuid(), 'standard'), '0123456789', 'video/mp4'), 'kit.limits.play', 60)
        : '/_kit/limits/picture/'.$files->storeGenerated(ObjectPath::cmsImage(), '0123456789', 'image/png')->id;
}

function storageLimitsAsk(string $address): TestResponse
{
    return test()->get($address, ['Range' => 'bytes=0-1']);
}

/** An answer that says "not now", keeps nothing in a cache and shows nothing of the inside. */
function storageLimitsExpectNotNow(TestResponse $answer): void
{
    expect($answer->getStatusCode())->toBe(503)
        ->and((string) $answer->headers->get('Cache-Control'))->not->toContain('public')
        ->and((string) $answer->getContent())->not->toContain('0123')->not->toContain('dorodi-test');
}

dataset('what anybody may read', ['a piece of a video', 'a picture']);

it('gives up on a storage that takes the call and never answers, after one try', function (string $kind): void {
    $address = storageLimitsAddress($kind);
    $silent = proc_open([PHP_BINARY, '-r', STORAGE_LIMITS_SILENT], [['pipe', 'r'], ['pipe', 'w']], $pipes);
    storageLimitsUse(['endpoint' => 'http://'.trim((string) fgets($pipes[1]))] + $this->storage);

    $began = hrtime(true);
    $answer = storageLimitsAsk($address);
    $seconds = (hrtime(true) - $began) / 1e9;

    fwrite($pipes[0], "enough\n");
    $calls = (int) fgets($pipes[1]);
    proc_close($silent);
    storageLimitsExpectNotNow($answer);
    expect($seconds)->toBeGreaterThan(1.5)->toBeLessThan(4.0)
        ->and($calls)->toBe(1);
})->with('what anybody may read');

it('says so at once when nobody listens', function (string $kind): void {
    $address = storageLimitsAddress($kind);
    $closed = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($closed, false);
    fclose($closed);
    storageLimitsUse(['endpoint' => "http://{$name}"] + $this->storage);

    storageLimitsExpectNotNow(storageLimitsAsk($address));
})->with('what anybody may read');

it('says the same when the storage itself is out of order, and does not ask again', function (string $kind): void {
    $address = storageLimitsAddress($kind);
    $asked = 0;
    storageLimitsUse(['http_handler' => function () use (&$asked) {
        $asked++;

        // In the form of the real handler of the S3 client, which refuses every answer that is an error.
        return Create::rejectionFor(['exception' => new RuntimeException('503'), 'response' => new StorageAnswer(503), 'connection_error' => false]);
    }] + $this->storage);

    storageLimitsExpectNotNow(storageLimitsAsk($address));
    expect($asked)->toBe(1);
})->with('what anybody may read');

it('takes the limits from the configuration for public reads, and sets none for a private file', function (): void {
    $files = app(FileStore::class);
    $vault = $files->storeGenerated(ObjectPath::vault(Person::factory()->create()->id), 'a health file', 'application/pdf');
    $recording = $files->storeGenerated(ObjectPath::export((string) Str::uuid()), 'a long file', 'application/zip');
    $addresses = [storageLimitsAddress('a piece of a video'), storageLimitsAddress('a picture')];
    $send = default_http_handler();
    $limits = [];
    storageLimitsUse(['http_handler' => function (RequestInterface $request, array $options) use ($send, &$limits) {
        $limits[] = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return $send($request, $options);
    }] + $this->storage);

    storageLimitsAsk($addresses[0])->assertStatus(206);
    storageLimitsAsk($addresses[1])->assertOk();
    $private = [app(FileStore::class)->read($vault), app(FileStore::class)->read($recording)];

    expect($private)->toBe(['a health file', 'a long file'])
        ->and($limits)->toEqual([[1, 2], [1, 2], [null, null], [null, null]]);
});

it('has limits a visitor can live with', function (): void {
    $shipped = (require config_path('core.php'))['files']['public_read'];

    expect($shipped['connect_seconds'])->toBeGreaterThan(0)->toBeLessThanOrEqual(5)
        ->and($shipped['total_seconds'])->toBeGreaterThan($shipped['connect_seconds'])->toBeLessThanOrEqual(30);
});
