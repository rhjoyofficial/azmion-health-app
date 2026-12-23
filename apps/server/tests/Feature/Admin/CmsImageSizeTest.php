<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SiteFixtures;

/*
 * The size of a website picture in its own row (files.width_px, files.height_px): written at the upload from the picture
 * the server drew, and by `cms:image-variants` for a picture that was stored before. Only an original has one.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/**
 * Uploads a picture as a content editor does and gives its id.
 *
 * @param  array<string, mixed>  $more  what a browser could send beside the file
 */
function cmsSizeUpload(string $bytes, array $more = []): string
{
    SettingsFixtures::adminLogin(['CE']);

    return (string) test()->post('/admin/cms/images', ['file' => UploadedFile::fake()->createWithContent('picture.jpg', $bytes), ...$more], ['Accept' => 'application/json'])
        ->assertStatus(201)->json('fileId');
}

/** A picture stored before its size was kept. */
function cmsSizeOld(int $width, int $height): string
{
    $id = CmsFixtures::liveImage(ContentFixtures::png($width, $height))->id;
    DB::table('files')->where('id', $id)->update(['width_px' => null, 'height_px' => null]);

    return $id;
}

/** @return array{int|null, int|null} */
function cmsSizeOf(string $fileId): array
{
    $row = DB::table('files')->where('id', $fileId)->first(['width_px', 'height_px']);

    return [$row?->width_px, $row?->height_px];
}

it('keeps the size of an uploaded picture, and none for its copies', function (): void {
    $id = cmsSizeUpload(CmsFixtures::jpeg(1200, 700));

    expect(cmsSizeOf($id))->toBe([1200, 700])
        ->and(DB::table('files')->where('object_key', 'like', "cms-variants/{$id}/%")->count())->toBe(2)
        ->and(DB::table('files')->where('object_key', 'like', "cms-variants/{$id}/%")->whereNotNull('width_px')->count())->toBe(0);
});

it('keeps the size after the picture was turned by its camera mark', function (): void {
    // Orientation 6: stored 400 x 200, shown 200 x 400.
    $id = cmsSizeUpload(CmsFixtures::jpeg(400, 200, CmsFixtures::exifWithLocation()));

    $stored = getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($id)));
    expect(cmsSizeOf($id))->toBe([200, 400])
        ->and([$stored[0] ?? null, $stored[1] ?? null])->toBe([200, 400]);
});

it('keeps the size after a large picture was made smaller', function (): void {
    expect(cmsSizeOf(cmsSizeUpload(CmsFixtures::jpeg(5000, 1000))))->toBe([4096, 819]);
});

it('never takes a size from the browser', function (): void {
    $id = cmsSizeUpload(CmsFixtures::jpeg(400, 200), ['width' => 9, 'height' => 9, 'width_px' => 9, 'height_px' => 9]);

    expect(cmsSizeOf($id))->toBe([400, 200]);
});

it('fills the size of older pictures with the command, once, also of one too small for copies', function (): void {
    $wide = cmsSizeOld(1000, 500);
    $small = cmsSizeOld(64, 48);
    $gone = cmsSizeOld(600, 300);
    DB::table('files')->where('id', $gone)->update(['deleted_at' => DB::raw('now()')]);
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(300, 200), 'image/png')->id;

    $this->artisan('cms:image-variants')->expectsOutputToContain('Pictures looked at: 2. Copies made: 2. Sizes written: 2.')->assertExitCode(0);

    expect(cmsSizeOf($wide))->toBe([1000, 500])
        ->and(cmsSizeOf($small))->toBe([64, 48])
        ->and(cmsSizeOf($gone))->toBe([null, null])
        ->and(cmsSizeOf($logo))->toBe([null, null]);

    $this->artisan('cms:image-variants')->expectsOutputToContain('Pictures looked at: 2. Copies made: 0. Sizes written: 0.')->assertExitCode(0);
    expect(cmsSizeOf($wide))->toBe([1000, 500]);
});

it('fills the size of a picture that already has every copy', function (): void {
    $id = cmsSizeOld(1000, 500);
    SiteFixtures::imageCopy($id, 480);
    SiteFixtures::imageCopy($id, 960);

    $this->artisan('cms:image-variants')->expectsOutputToContain('Copies made: 0. Sizes written: 1.')->assertExitCode(0);

    expect(cmsSizeOf($id))->toBe([1000, 500]);
});

it('leaves the size of a file that is no picture empty, names it, and fills the others', function (): void {
    $broken = app(FileStore::class)->storeGenerated(ObjectPath::cmsImage(), 'these bytes are no picture', 'image/png')->id;
    $good = cmsSizeOld(600, 300);

    $this->artisan('cms:image-variants')->expectsOutputToContain('Sizes written: 1.')->expectsOutputToContain($broken)->assertExitCode(1);

    expect(cmsSizeOf($broken))->toBe([null, null])->and(cmsSizeOf($good))->toBe([600, 300]);
});
