<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\LiveCmsImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * CMS pictures (plan-WP-09 decision 44, as rebuilt on 18 Dec 2026). POST /admin/cms/images (admin.web_pages.edit, the
 * limiter `upload`): PNG or JPEG sniffed, at most `uploads.max_original_mb`, re-encoded by the base's ImageReencoder
 * with downscale (orientation applied, EXIF and GPS dropped, the type out is the type in, a long side above 4096 made
 * 4096; a key-colour PNG loses its see-through colour when made smaller, and is accepted). Stored in public-media under
 * cms/images/{fileId}, answered as JSON 201 { fileId, url }, served by /media/{file}. An image block names only a live
 * original (LiveCmsImage): a WP-10 copy or any other key is refused at save and at publish, and a publish checks every
 * image again under a lock (422 image_deleted). DELETE /admin/cms/images/{file} (reason) takes a picture back with every
 * copy under cms-variants/{id}/, refused with 409 image_in_use while a published or scheduled version names it.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function cmsImageUpload(mixed $test, string $bytes, string $name = 'picture.jpg'): TestResponse
{
    return $test->post('/admin/cms/images', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);
}

it('stores a phone photo upright, without its EXIF and location, as a JPEG under cms/images/{id}', function (): void {
    $user = SettingsFixtures::adminLogin(['CE']);
    $photo = CmsFixtures::jpeg(400, 200, CmsFixtures::exifWithLocation('GPS 22.1500N 90.1200E'));

    $answer = cmsImageUpload($this, $photo)->assertStatus(201)->json();

    $file = StoredFile::query()->findOrFail($answer['fileId']);
    $stored = app(FileStore::class)->read($file);
    expect($file->bucket->value)->toBe('public-media')
        ->and($file->object_key)->toBe("cms/images/{$file->id}")
        ->and($file->mime)->toBe('image/jpeg')
        ->and(getimagesizefromstring($stored))->toMatchArray([0 => 200, 1 => 400])
        ->and($stored)->not->toContain('Exif')
        ->and($stored)->not->toContain('GPS 22.1500N')
        ->and($answer['url'])->toEndWith("/media/{$file->id}")
        ->and(LiveCmsImage::find($file->id)?->id)->toBe($file->id)
        ->and(DB::table('audit_logs')->where('action', 'cms.image_uploaded')->where('subject_id', $file->id)->count())->toBe(1)
        ->and(DB::table('files')->where('id', $file->id)->value('uploaded_by'))->toBe($user->id);

    $this->get("/media/{$file->id}")->assertOk();
});

it('keeps a PNG a PNG with its alpha, and makes a long side above 4096 into 4096', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $png = cmsImageUpload($this, ContentFixtures::png(300, 100), 'logo.png')->assertStatus(201)->json('fileId');
    $wide = cmsImageUpload($this, CmsFixtures::jpeg(5000, 1000))->assertStatus(201)->json('fileId');

    $pngFile = StoredFile::query()->findOrFail($png);
    $wideSize = getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($wide)));
    expect($pngFile->mime)->toBe('image/png')
        ->and(app(FileStore::class)->read($pngFile))->toStartWith("\x89PNG")
        ->and($wideSize[0] ?? null)->toBe(4096)
        ->and($wideSize['mime'] ?? null)->toBe('image/jpeg');
});

it('accepts a true-colour PNG with a key colour above 4096 px and stores it at 4096 on its long side (verifier B-3)', function (): void {
    SettingsFixtures::adminLogin(['CE']);

    $id = cmsImageUpload($this, CmsFixtures::keyColourPng(4200, 1000), 'banner.png')->assertStatus(201)->json('fileId');

    $size = getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($id)));
    expect(max($size[0] ?? 0, $size[1] ?? 0))->toBe(4096)
        ->and($size['mime'] ?? null)->toBe('image/png');
});

it('refuses what is not a picture it can keep, with the words of the reason, and stores nothing', function (Closure $bytes, string $words): void {
    SettingsFixtures::adminLogin(['CE']);

    $response = cmsImageUpload($this, $bytes());

    $response->assertStatus(422)->assertJsonValidationErrors(['file']);
    expect($response->json('errors.file.0'))->toBe(Words::get($words))
        ->and(DB::table('files')->count())->toBe(0);
})->with([
    'an SVG' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="9" height="9"/></svg>', 'admin_cms.image.refused'],
    'a GIF' => [function (): string {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }, 'admin_cms.image.refused'],
    'a header that declares 30000 x 30000' => [fn (): string => "\x89PNG\r\n\x1A\n".ContentFixtures::chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 6, 0, 0, 0))
        .ContentFixtures::chunk('IDAT', (string) gzcompress(str_repeat("\0", 1000), 9)).ContentFixtures::chunk('IEND'), 'admin_errors.image_too_large'],
    'pixel data that goes on after the picture' => [fn (): string => ContentFixtures::handPng(200, 200, extraPixels: str_repeat("\0", 50_000)), 'admin_errors.image_unreadable'],
    'data after the end of the stream' => [fn (): string => ContentFixtures::handPng(200, 200, afterStream: 'PK hidden archive'), 'admin_errors.image_unreadable'],
]);

it('refuses a file above uploads.max_original_mb', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    app(SettingsService::class)->asSystem()->set('uploads.max_original_mb', 1, SettingScope::global(), 'Small cap for the test');

    $response = cmsImageUpload($this, ContentFixtures::handPng(200, 200, beforePixels: ContentFixtures::chunk('zTXt', random_bytes(1_100_000))), 'big.png');

    $response->assertStatus(422)->assertJsonValidationErrors(['file']);
    expect($response->json('errors.file.0'))->toBe(Words::get('admin_cms.image.refused'))
        ->and(DB::table('files')->count())->toBe(0);
});

it('refuses an upload without a file', function (): void {
    SettingsFixtures::adminLogin(['CE']);

    $this->postJson('/admin/cms/images', [])->assertStatus(422)->assertJsonValidationErrors(['file']);
});

it('lets CE and ADM upload with no step-up, and nobody else', function (): void {
    SettingsFixtures::adminLogin(['OPS'], stepUp: true);
    cmsImageUpload($this, CmsFixtures::jpeg())->assertForbidden();
    SettingsFixtures::adminLogin(['ML'], stepUp: true);
    cmsImageUpload($this, CmsFixtures::jpeg())->assertForbidden();
    expect(DB::table('files')->count())->toBe(0);

    SettingsFixtures::adminLogin(['CE']);
    cmsImageUpload($this, CmsFixtures::jpeg())->assertStatus(201);
    SettingsFixtures::adminLogin(['ADM']);
    cmsImageUpload($this, CmsFixtures::jpeg())->assertStatus(201);
});

it('counts uploads against the limiter upload: the request after the last allowed one is a 429 and writes no file', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    app(SettingsService::class)->asSystem()->set('rate_limits.upload', [2, 60], SettingScope::global(), 'Small window for the test');

    cmsImageUpload($this, CmsFixtures::jpeg())->assertStatus(201);
    cmsImageUpload($this, CmsFixtures::jpeg())->assertStatus(201);
    $refused = cmsImageUpload($this, CmsFixtures::jpeg());

    $refused->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull()
        ->and(DB::table('files')->count())->toBe(2);
});

it('refuses an image block that names a WP-10 copy or another cms key, at save', function (string $kind): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $original = CmsFixtures::liveImage();
    $id = $kind === 'copy' ? ContentFixtures::fileRow("cms-variants/{$original->id}/w480") : ContentFixtures::fileRow('cms/other/x');

    $response = $this->postJson("/admin/cms/entries/{$entry->id}/versions", CmsFixtures::saveBody($entry, [CmsFixtures::paragraph(), CmsFixtures::imageBlock($id)]));

    $response->assertStatus(422)->assertJsonValidationErrors(['blocks.1.fileId']);
    expect($response->json('errors')['blocks.1.fileId'][0])->toBe(Words::get('admin_cms.error.block.image_not_live'))
        ->and(DB::table('cms_entry_versions')->where('entry_id', $entry->id)->count())->toBe(1);
})->with(['copy', 'other key']);

it('refuses to publish a version whose image is not a live original, as image_deleted', function (string $kind): void {
    SettingsFixtures::adminLogin(['CE']);
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $original = CmsFixtures::liveImage();
    $id = match ($kind) {
        'copy' => ContentFixtures::fileRow("cms-variants/{$original->id}/w480"),
        'other key' => ContentFixtures::fileRow('cms/other/x'),
        'deleted' => $original->id,
    };
    if ($kind === 'deleted') {
        app(FileStore::class)->delete($original);
    }
    $version = CmsFixtures::version($entry, ['blocks' => [CmsFixtures::imageBlock($id)]]);

    $response = $this->postJson("/admin/cms/entries/{$entry->id}/publish", ['versionId' => $version->id]);

    $response->assertStatus(422)->assertJsonPath('code', 'image_deleted');
    expect($response->json('errors.versionId.0'))->toBe(Words::get('admin_cms.error.image_deleted'))
        ->and(CmsFixtures::row($entry)->status)->toBe('draft');
})->with(['copy', 'other key', 'deleted']);

it('takes a picture back with every copy: rows marked deleted, /media 404, LiveCmsImage null, an audit row with the reason', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $original = CmsFixtures::liveImage();
    $copies = [ContentFixtures::fileRow("cms-variants/{$original->id}/w480"), ContentFixtures::fileRow("cms-variants/{$original->id}/w960")];
    $unrelated = ContentFixtures::fileRow('cms-variants/'.Str::uuid7().'/w480');
    $entry = CmsFixtures::entry('post', 'winter-cough');
    CmsFixtures::version($entry, ['blocks' => [CmsFixtures::imageBlock($original->id)]]);
    $this->get("/media/{$original->id}")->assertOk();

    $this->deleteJson("/admin/cms/images/{$original->id}", ['reason' => 'A patient face by mistake'])->assertStatus(303);

    expect(DB::table('files')->where('id', $original->id)->value('deleted_at'))->not->toBeNull()
        ->and(DB::table('files')->whereIn('id', $copies)->whereNull('deleted_at')->count())->toBe(0)
        ->and(DB::table('files')->where('id', $unrelated)->value('deleted_at'))->toBeNull()
        ->and(LiveCmsImage::find($original->id))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'cms.image_deleted')->where('subject_id', $original->id)->value('reason'))->toBe('A patient face by mistake');
    $this->get("/media/{$original->id}")->assertNotFound();
});

it('refuses to take back a picture a published or a scheduled version names, with 409 image_in_use', function (string $how): void {
    SettingsFixtures::adminLogin(['CE']);
    $original = CmsFixtures::liveImage();
    $entry = CmsFixtures::entry('post', 'winter-cough');
    $version = CmsFixtures::version($entry, ['blocks' => [CmsFixtures::paragraph(), CmsFixtures::imageBlock($original->id)]]);
    $how === 'published' ? CmsFixtures::publish($entry, $version) : CmsFixtures::schedule($entry, $version, '2027-02-01 05:00:00+00');

    $response = $this->deleteJson("/admin/cms/images/{$original->id}", ['reason' => 'Not needed']);

    $response->assertStatus(409)->assertJsonPath('code', 'image_in_use');
    expect(LiveCmsImage::find($original->id)?->id)->toBe($original->id);
})->with(['published', 'scheduled']);

it('answers 404 for a delete of a copy, a logo, an unknown id, and needs a reason', function (): void {
    SettingsFixtures::adminLogin(['CE']);
    $original = CmsFixtures::liveImage();

    $this->deleteJson('/admin/cms/images/'.ContentFixtures::fileRow("cms-variants/{$original->id}/w480"), ['reason' => 'x'])->assertNotFound();
    $this->deleteJson('/admin/cms/images/'.ContentFixtures::fileRow('brand/{id}'), ['reason' => 'x'])->assertNotFound();
    $this->deleteJson('/admin/cms/images/'.Str::uuid7(), ['reason' => 'x'])->assertNotFound();
    $this->deleteJson("/admin/cms/images/{$original->id}", ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors(['reason']);

    SettingsFixtures::adminLogin(['OPS']);
    $this->deleteJson("/admin/cms/images/{$original->id}", ['reason' => 'x'])->assertForbidden();

    expect(LiveCmsImage::find($original->id)?->id)->toBe($original->id);
});
