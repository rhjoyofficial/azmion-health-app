<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Time\TestClock;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Where the pieces of a film and the subtitles lie, and FileStore::servePrivate(): a small file for somebody who is signed in
 * (plan-WP-23 decisions 1, 24 and 29). Real Garage S3, test buckets only.
 */

const FILM_VTT = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nPlain words\n";

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->files = app(FileStore::class);
    foreach (['yes' => true, 'no' => false, 'truthy' => 1] as $name => $answer) {
        Route::get("/_kit/private/{$name}/{file}", fn (Request $request, string $file) => app(FileStore::class)
            ->servePrivate($request, StoredFile::query()->findOrFail($file), fn (StoredFile $stored): mixed => $answer));
    }
});

afterEach(function (): void {
    foreach (StoredFile::query()->get() as $file) {
        Storage::build(['bucket' => $file->bucket->s3Name(), 'throw' => false] + config('filesystems.disks.s3'))->delete($file->object_key);
    }
});

it('puts a piece into staging under its upload, and subtitles beside their video', function (): void {
    [$upload, $video, $file] = [(string) Str::uuid7(), (string) Str::uuid(), (string) Str::uuid7()];
    $piece = ObjectPath::healthVideoPiece($upload, 12);
    $captions = ObjectPath::healthVideoCaptions($video);

    expect([$piece->bucket, $piece->key($file, now()->toImmutable())])->toBe([Bucket::Staging, "film-pieces/{$upload}/12/{$file}"])
        ->and([$captions->bucket, $captions->key($file, now()->toImmutable())])->toBe([Bucket::HealthVideos, "videos/{$video}/captions/{$file}.vtt"])
        ->and(fn () => ObjectPath::healthVideoPiece($upload, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ObjectPath::healthVideoPiece('../x', 1))->toThrow(InvalidArgumentException::class);
});

it('sends a small file to whoever may see it now, and lets no store keep it', function (): void {
    $file = $this->files->storeGenerated(ObjectPath::healthVideoCaptions((string) Str::uuid()), FILM_VTT, 'text/vtt');

    $answer = $this->get("/_kit/private/yes/{$file->id}")->assertOk();
    expect($answer->streamedContent())->toBe(FILM_VTT)
        ->and($answer->headers->get('Content-Type'))->toStartWith('text/vtt')
        ->and($answer->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($answer->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($answer->headers->get('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($answer->headers->get('Cross-Origin-Resource-Policy'))->toBe('same-origin');

    $this->get("/_kit/private/no/{$file->id}")->assertNotFound();
    $this->get("/_kit/private/truthy/{$file->id}")->assertNotFound();
});

it('never sends a health file, a film or a deleted file this way', function (ObjectPath $path, string $mime): void {
    $file = $this->files->storeGenerated($path, 'bytes', $mime);

    $this->get("/_kit/private/yes/{$file->id}")->assertNotFound();
})->with([
    'a file of a person' => fn (): array => [ObjectPath::vault(Person::factory()->create()->id), 'text/vtt'],
    'an original film' => fn (): array => [ObjectPath::healthVideoSource((string) Str::uuid()), 'video/mp4'],
    'a piece' => fn (): array => [ObjectPath::healthVideoPiece((string) Str::uuid7(), 1), 'application/octet-stream'],
]);

it('sends nothing of a deleted file', function (): void {
    $file = $this->files->storeGenerated(ObjectPath::healthVideoCaptions((string) Str::uuid()), FILM_VTT, 'text/vtt');
    $this->files->delete($file);

    $this->get("/_kit/private/yes/{$file->id}")->assertNotFound();
});
