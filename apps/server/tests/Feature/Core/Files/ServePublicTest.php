<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FactorsFixtures;

/*
 * FileStore::servePublic() (plan-WP-09 decision 28): a public-media file, with no signature, only while the
 * caller's own rule says it is public now; no session, no cookie; the headers of decision 28. The routes that use it
 * (`/brand/logo/{file}`, `/media/{file}`) are group D's, with their tests in PublicFileTest. Real Garage S3, test
 * buckets only; every object a test writes is removed in afterEach.
 */

const SERVE_PUBLIC_PNG = "\x89PNG\r\n\x1A\n serve-public test bytes";

/** A route outside the `web` group (no session middleware), the way the picture routes are registered. */
function servePublicRoute(string $path, Closure $isPublicNow, int $maxAge, bool $immutable = false): void
{
    Route::get("/_kit/public/{$path}/{file}", fn (Request $request, string $file) => app(FileStore::class)
        ->servePublic($request, StoredFile::query()->findOrFail($file), $isPublicNow, $maxAge, $immutable));
}

beforeEach(function (): void {
    $this->cacheDir = storage_path('framework/cache/test-serve-public-'.bin2hex(random_bytes(4)));
    config(['cache.default' => 'file', 'cache.stores.file.path' => $this->cacheDir]);
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    FactorsFixtures::allowSettings();
    $this->files = app(FileStore::class);

    servePublicRoute('yes', fn (StoredFile $file): bool => true, 86400);
    servePublicRoute('no', fn (StoredFile $file): bool => false, 86400);
    servePublicRoute('logo', fn (StoredFile $file): bool => true, 31536000, immutable: true);
    servePublicRoute('truthy', fn (StoredFile $file): int => 1, 86400);
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => false] + config('filesystems.disks.s3'))->delete($file->object_key);
    }
    File::deleteDirectory($this->cacheDir);
});

it('serves a public-media file the caller says is public, with the headers of decision 28 and no cookie', function (): void {
    $file = $this->files->store(ObjectPath::cmsImage(), SERVE_PUBLIC_PNG, 'picture.png');

    $response = $this->get("/_kit/public/yes/{$file->id}");

    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Content-Length', (string) strlen(SERVE_PUBLIC_PNG))
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'");
    expect($response->streamedContent())->toBe(SERVE_PUBLIC_PNG)
        ->and($response->headers->get('Cache-Control'))->toBe('max-age=86400, public')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->headers->has('Set-Cookie'))->toBeFalse();
});

it('adds immutable only when the caller asks (the logo)', function (): void {
    $file = $this->files->store(ObjectPath::brand(), SERVE_PUBLIC_PNG, 'logo.png');

    $logo = $this->get("/_kit/public/logo/{$file->id}");
    $picture = $this->get("/_kit/public/yes/{$file->id}");

    expect($logo->headers->get('Cache-Control'))->toBe('immutable, max-age=31536000, public')
        ->and($picture->headers->get('Cache-Control'))->not->toContain('immutable');
});

it('answers 404 when the caller says the file is not public now, or answers anything but true', function (): void {
    $file = $this->files->store(ObjectPath::cmsImage(), SERVE_PUBLIC_PNG);

    $this->get("/_kit/public/no/{$file->id}")->assertNotFound();
    $this->get("/_kit/public/truthy/{$file->id}")->assertNotFound();
});

it('answers 404 for a deleted file even when the caller says yes', function (): void {
    $file = $this->files->store(ObjectPath::cmsImage(), SERVE_PUBLIC_PNG);
    $this->files->delete($file);

    $this->get("/_kit/public/yes/{$file->id}")->assertNotFound();
});

it('never serves a file of another bucket, whatever the caller says', function (): void {
    $personId = Person::factory()->create()->id;
    $vault = $this->files->store(ObjectPath::vault($personId), SERVE_PUBLIC_PNG);

    $this->get("/_kit/public/yes/{$vault->id}")->assertNotFound();
});

it('refuses a negative cache time', function (): void {
    $file = $this->files->store(ObjectPath::cmsImage(), SERVE_PUBLIC_PNG);
    servePublicRoute('negative', fn (StoredFile $file): bool => true, -1);

    $this->withoutExceptionHandling();
    expect(fn () => $this->get("/_kit/public/negative/{$file->id}"))->toThrow(InvalidArgumentException::class);
});
