<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\ImageVariants;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Modules\Admin\Actions\CmsImageCopies;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;
use Tests\Support\SiteFixtures;

/*
 * Small WebP copies of website pictures (plan-WP-10 decision 31, and the server half of 32 and 33), against the real
 * storage of the tests. An upload makes one copy per width of `site.image_widths`, never wider than the picture, under
 * cms-variants/{id}/w{width}; the smallest one meets `low_data.image_max_kb` or is left out. GET /media/{file}/{width}
 * answers exactly while /media/{file} does (LiveCmsImage), and only for a width that has a copy. `cms:image-variants`
 * makes the missing copies of older pictures; `--prune` removes copies whose original is gone.
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** A picture of many colours: `photo` compresses like a photo, `noise` hardly at all. */
function cmsCopiesPicture(int $width, int $height, string $kind = 'photo'): string
{
    $image = imagecreatetruecolor($width, $height);
    if ($kind === 'noise') {
        mt_srand(20261223);
        $tile = imagecreatetruecolor(128, 128);
        for ($y = 0; $y < 128; $y++) {
            for ($x = 0; $x < 128; $x++) {
                imagesetpixel($tile, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        imagesettile($image, $tile);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, IMG_COLOR_TILED);
    } else {
        for ($x = 0; $x < $width; $x++) {
            imageline($image, $x, 0, $x, $height - 1, (int) imagecolorallocate($image, intdiv(255 * $x, $width), 120, 255 - intdiv(255 * $x, $width)));
        }
    }
    ob_start();
    imagejpeg($image, null, 90);

    return (string) ob_get_clean();
}

/** Uploads a picture as a content editor does and gives its id. */
function cmsCopiesUpload(string $bytes): string
{
    SettingsFixtures::adminLogin(['CE']);

    return (string) test()->post('/admin/cms/images', ['file' => UploadedFile::fake()->createWithContent('picture.jpg', $bytes)], ['Accept' => 'application/json'])
        ->assertStatus(201)->json('fileId');
}

/** A live website picture stored before copies existed: the original only. */
function cmsCopiesOld(int $width, int $height): string
{
    return CmsFixtures::liveImage(ContentFixtures::png($width, $height))->id;
}

/** A copy that is really stored under any id, whether or not a live original has that id. */
function cmsCopiesPlant(string $fileId, int $width = 480): StoredFile
{
    return app(FileStore::class)->storeGenerated(ObjectPath::cmsImageVariant($fileId, $width), "a planted copy {$width}", ImageVariants::MIME);
}

/** @return array<string, string> object key => row id of the live copies of one picture, by width */
function cmsCopiesRows(string $fileId): array
{
    return DB::table('files')->where('bucket', 'public-media')->where('object_key', 'like', "cms-variants/{$fileId}/%")->whereNull('deleted_at')
        ->orderByRaw('length(object_key), object_key')->pluck('id', 'object_key')->all();
}

/** @return list<int> the widths a page may offer */
function cmsCopiesWidths(string $fileId): array
{
    return array_column(app(CmsImageCopies::class)->forFiles([$fileId])[$fileId] ?? [], 'width');
}

function cmsCopiesObjectExists(string $key): bool
{
    $base = config('filesystems.disks.'.config('core.files.disks.public-media'));

    return Storage::build(['bucket' => config('core.files.buckets.public-media'), 'throw' => true] + (is_array($base) ? $base : []))->exists($key);
}

function cmsCopiesMarkDeleted(string $fileId): void
{
    DB::table('files')->where('id', $fileId)->update(['deleted_at' => DB::raw('now()')]);
}

it('makes one WebP copy per width of the setting at an upload, each with a row of its own', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));

    $rows = StoredFile::query()->where('object_key', 'like', 'cms-variants/%')->orderBy('size_bytes')->get();
    $editor = DB::table('files')->where('id', $id)->value('uploaded_by');
    expect($rows->pluck('object_key')->all())->toBe(["cms-variants/{$id}/w480", "cms-variants/{$id}/w960"])
        ->and($editor)->not->toBeNull();
    foreach ([[480, 240], [960, 480]] as $index => [$width, $height]) {
        $row = $rows[$index];
        $size = getimagesizefromstring(app(FileStore::class)->read($row));
        expect($row->bucket->value)->toBe('public-media')
            ->and($row->mime)->toBe('image/webp')
            ->and($row->uploaded_by)->toBe($editor)
            ->and($row->owner_person_id)->toBeNull()
            ->and($row->id)->not->toBe($id)
            ->and([$size[0] ?? 0, $size[1] ?? 0, $size['mime'] ?? ''])->toBe([$width, $height, 'image/webp']);
    }
    expect(app(CmsImageCopies::class)->forFiles([$id]))->toBe([$id => [
        ['width' => 480, 'bytes' => $rows[0]->size_bytes], ['width' => 960, 'bytes' => $rows[1]->size_bytes],
    ]]);
});

it('never makes a copy wider than the picture', function (int $width, array $widths): void {
    expect(cmsCopiesWidths(cmsCopiesUpload(cmsCopiesPicture($width, 300))))->toBe($widths);
})->with([
    'as wide as the largest copy' => [960, [480, 960]],
    'one pixel less' => [959, [480]],
    'as wide as the smallest copy' => [480, [480]],
]);

it('makes no copy of a picture smaller than every width, and serves it as it is', function (): void {
    $small = cmsCopiesUpload(cmsCopiesPicture(479, 300));
    $large = cmsCopiesUpload(cmsCopiesPicture(480, 300));

    expect(cmsCopiesRows($small))->toBe([])->and(cmsCopiesRows($large))->toHaveCount(1);
    $this->get("/media/{$small}")->assertOk();
    $this->get("/media/{$small}/480")->assertNotFound();
});

it('follows site.image_widths, in any order, for the next upload', function (): void {
    SiteFixtures::setting('site.image_widths', [640, 200]);

    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));

    expect(cmsCopiesWidths($id))->toBe([200, 640]);
    $this->get("/media/{$id}/200")->assertOk();
    $this->get("/media/{$id}/480")->assertNotFound();
});

it('writes the smallest copy at a lower quality until it meets low_data.image_max_kb, and only that one', function (): void {
    $picture = cmsCopiesPicture(1000, 1000, 'noise');
    $stored = (new ImageReencoder)->reencode($picture, new ImageLimits(downscale: true));
    $full = strlen((new ImageVariants)->make($stored, [480])[0]->bytes);
    $kb = intdiv($full, 1024) - 1;
    SiteFixtures::setting('low_data.image_max_kb', $kb);

    $copies = app(CmsImageCopies::class)->forFiles([$id = cmsCopiesUpload($picture)])[$id];

    expect(array_column($copies, 'width'))->toBe([480, 960])
        ->and($copies[0]['bytes'])->toBeLessThanOrEqual($kb * 1024)
        ->and($copies[1]['bytes'])->toBeGreaterThan($kb * 1024);
});

it('leaves the smallest copy out when no quality meets low_data.image_max_kb: the larger one is still there', function (): void {
    SiteFixtures::setting('low_data.image_max_kb', 1);

    $id = cmsCopiesUpload(cmsCopiesPicture(1000, 1000, 'noise'));

    expect(cmsCopiesWidths($id))->toBe([960]);
    $this->get("/media/{$id}/480")->assertNotFound();
});

it('keeps nothing of an upload when a copy cannot be stored', function (): void {
    StoredFile::creating(function (StoredFile $file): void {
        if (str_ends_with($file->object_key, '/w960')) {
            throw new RuntimeException('no room for the second copy');
        }
    });
    SettingsFixtures::adminLogin(['CE']);

    $this->post('/admin/cms/images', ['file' => UploadedFile::fake()->createWithContent('picture.jpg', cmsCopiesPicture(1200, 600))], ['Accept' => 'application/json'])
        ->assertStatus(500);

    expect(DB::table('files')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'cms.image_uploaded')->count())->toBe(0);
});

it('serves a copy with the headers of the original, no cookie, and only two reads of the files table', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));
    $copy = StoredFile::query()->where('object_key', "cms-variants/{$id}/w480")->firstOrFail();
    $answer = null;

    $queries = SiteFixtures::queries(function () use (&$answer, $id): void {
        $answer = $this->get("/media/{$id}/480");
    });

    $answer->assertOk()
        ->assertHeader('Content-Type', 'image/webp')
        ->assertHeader('Content-Length', (string) $copy->size_bytes)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'")
        ->assertHeader('Cache-Control', 'max-age=86400, public')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect($answer->streamedContent())->toBe(app(FileStore::class)->read($copy))
        ->and($answer->headers->getCookies())->toBe([])
        ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"files"')))->toHaveCount(2);
    $this->get('/media/'.strtoupper($id).'/480')->assertOk();
});

it('answers 404 for a width without a copy and for a width written another way', function (string $width): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));
    $this->get("/media/{$id}/480")->assertOk();

    $this->get("/media/{$id}/{$width}")->assertNotFound();
})->with(['481', '1920', '0480', '00', '0000', '048', '48', '9999', '4', 'w480', '480x', '-480', '%20480']);

/*
 * A copy never answers where its original would not, and an original never answers where its copy would not: each case has a
 * copy really stored under its id, so only the rule about the original can refuse it.
 */
it('answers for a copy exactly when it answers for the original', function (Closure $file, int $status): void {
    $id = $file();
    cmsCopiesPlant($id);

    expect([$this->get("/media/{$id}")->getStatusCode(), $this->get("/media/{$id}/480")->getStatusCode()])->toBe([$status, $status]);
})->with([
    'a live picture' => [fn (): string => cmsCopiesOld(64, 48), 200],
    'a deleted picture' => [function (): string {
        $id = cmsCopiesOld(64, 48);
        cmsCopiesMarkDeleted($id);

        return $id;
    }, 404],
    'the id of a copy' => [fn (): string => cmsCopiesPlant(cmsCopiesOld(64, 48))->id, 404],
    'a logo no brand save named' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png')->id, 404],
    'a logo in use' => [function (): string {
        $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');
        ContentFixtures::nameLogo($logo->id);

        return $logo->id;
    }, 404],
    'a file of a private bucket' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::invoice(), 'private', 'application/pdf')->id, 404],
    'the key of a picture in a private bucket' => [fn (): string => ContentFixtures::fileRow('cms/images/{id}', bucket: 'staging'), 404],
    'a picture under another cms key' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::cms((string) Str::uuid()), ContentFixtures::png(), 'image/png')->id, 404],
    'an unknown id' => [fn (): string => (string) Str::uuid(), 404],
]);

it('does not serve a copy that was deleted, or one whose key stands in a private bucket', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));
    $this->get("/media/{$id}/480")->assertOk();
    $this->get("/media/{$id}/960")->assertOk();

    DB::table('files')->where('object_key', "cms-variants/{$id}/w480")->update(['deleted_at' => DB::raw('now()')]);
    DB::table('files')->where('object_key', "cms-variants/{$id}/w960")->update(['bucket' => 'staging', 'encryption' => 'bucket']);

    $this->get("/media/{$id}/480")->assertNotFound();
    $this->get("/media/{$id}/960")->assertNotFound();
    DB::table('files')->where('object_key', "cms-variants/{$id}/w960")->update(['bucket' => 'public-media', 'encryption' => 'none']);
});

it('takes the copies back with the picture: 404 at once, rows marked, objects gone', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));
    $this->get("/media/{$id}/480")->assertOk();
    expect(cmsCopiesObjectExists("cms-variants/{$id}/w480"))->toBeTrue();

    $this->deleteJson("/admin/cms/images/{$id}", ['reason' => 'A patient face by mistake'])->assertStatus(303);

    foreach ([480, 960] as $width) {
        $this->get("/media/{$id}/{$width}")->assertNotFound();
        expect(cmsCopiesObjectExists("cms-variants/{$id}/w{$width}"))->toBeFalse();
    }
    expect(cmsCopiesRows($id))->toBe([]);
});

it('counts copies on the limiter of the pictures: 61 of them do not close the doctor list', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(500, 300));
    SiteFixtures::build();
    SiteFixtures::siteFakeDoctors();
    for ($i = 1; $i <= 61; $i++) {
        $status = $this->get("/media/{$id}/480")->getStatusCode();
        if ($status !== 200) {
            $this->fail("picture request {$i} answered {$status}");
        }
    }

    $this->get('/bn/doctors')->assertOk();
    $this->get('/bn/doctors?q=heart')->assertOk();

    SiteFixtures::setting('rate_limits.media', [61, 1]);
    $this->get("/media/{$id}/480")->assertStatus(429);
    $this->get('/bn/doctors')->assertOk();
});

it('fills the copies of older pictures, once, and says what it did', function (): void {
    $wide = cmsCopiesOld(1000, 500);
    $middle = cmsCopiesOld(600, 300);
    $small = cmsCopiesOld(64, 48);
    $gone = cmsCopiesOld(1000, 500);
    cmsCopiesMarkDeleted($gone);
    app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(1000, 500), 'image/png');

    $this->artisan('cms:image-variants')->expectsOutputToContain('Pictures looked at: 3. Copies made: 3.')->assertExitCode(0);

    $made = cmsCopiesRows($wide);
    expect(cmsCopiesWidths($wide))->toBe([480, 960])
        ->and(cmsCopiesWidths($middle))->toBe([480])
        ->and(cmsCopiesWidths($small))->toBe([])
        ->and(DB::table('files')->where('object_key', 'like', 'cms-variants/%')->count())->toBe(3)
        ->and(DB::table('files')->whereIn('id', $made)->whereNotNull('uploaded_by')->count())->toBe(0);
    $this->get("/media/{$wide}/960")->assertOk()->assertHeader('Content-Type', 'image/webp');

    $this->artisan('cms:image-variants')->expectsOutputToContain('Pictures looked at: 3. Copies made: 0.')->assertExitCode(0);
    expect(cmsCopiesRows($wide))->toBe($made);
});

it('makes the widths that a changed setting adds and keeps the copies that are there', function (): void {
    $id = cmsCopiesUpload(cmsCopiesPicture(1200, 600));
    $before = cmsCopiesRows($id);
    SiteFixtures::setting('site.image_widths', [240, 480, 1200]);

    $this->artisan('cms:image-variants')->expectsOutputToContain('Copies made: 2.')->assertExitCode(0);

    expect(cmsCopiesWidths($id))->toBe([240, 480, 960, 1200])
        ->and(array_intersect_key(cmsCopiesRows($id), $before))->toBe($before);
});

it('does not stop at a picture it cannot read: the others get their copies, the command names it and fails', function (): void {
    $lost = ContentFixtures::fileRow('cms/images/{id}');
    $broken = app(FileStore::class)->storeGenerated(ObjectPath::cmsImage(), 'these bytes are no picture', 'image/png')->id;
    $good = [cmsCopiesOld(600, 300), cmsCopiesOld(600, 300)];

    $this->artisan('cms:image-variants')
        ->expectsOutputToContain('Pictures looked at: 4. Copies made: 2.')
        ->expectsOutputToContain($lost)
        ->expectsOutputToContain($broken)
        ->assertExitCode(1);

    expect(array_map(cmsCopiesWidths(...), $good))->toBe([[480], [480]]);
});

it('leaves a key alone that a deleted copy still holds', function (): void {
    $id = cmsCopiesOld(1000, 500);
    cmsCopiesMarkDeleted(cmsCopiesPlant($id, 480)->id);

    $this->artisan('cms:image-variants')->expectsOutputToContain('Copies made: 1.')->assertExitCode(0);

    expect(cmsCopiesWidths($id))->toBe([960]);
});

it('removes with --prune only the copies whose original is gone, with a line in the audit log', function (): void {
    $live = cmsCopiesOld(1000, 500);
    $gone = cmsCopiesOld(1000, 500);
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png')->id;
    $kept = cmsCopiesPlant($live);
    $orphans = [cmsCopiesPlant($gone), cmsCopiesPlant((string) Str::uuid()), cmsCopiesPlant($logo)];
    cmsCopiesMarkDeleted($gone);

    $this->artisan('cms:image-variants')->assertExitCode(0);
    expect(DB::table('files')->whereIn('id', array_column($orphans, 'id'))->whereNull('deleted_at')->count())->toBe(3);
    $before = cmsCopiesRows($live);

    $this->artisan('cms:image-variants', ['--prune' => true])->expectsOutputToContain('Copies removed: 3.')->assertExitCode(0);

    expect(DB::table('files')->whereIn('id', array_column($orphans, 'id'))->whereNull('deleted_at')->count())->toBe(0)
        ->and(cmsCopiesRows($live))->toBe($before)
        ->and($before)->toContain($kept->id)
        ->and(DB::table('files')->whereIn('id', [$live, $logo])->whereNull('deleted_at')->count())->toBe(2)
        ->and(cmsCopiesObjectExists($kept->object_key))->toBeTrue();
    foreach ($orphans as $orphan) {
        expect(cmsCopiesObjectExists($orphan->object_key))->toBeFalse()
            ->and(DB::table('audit_logs')->where('action', 'file.deleted')->where('subject_id', $orphan->id)->value('reason'))->not->toBeNull();
    }
    $this->artisan('cms:image-variants', ['--prune' => true])->expectsOutputToContain('Copies removed: 0.')->assertExitCode(0);
});

it('makes no copy with --prune', function (): void {
    $id = cmsCopiesOld(1000, 500);

    $this->artisan('cms:image-variants', ['--prune' => true])->assertExitCode(0);
    expect(cmsCopiesWidths($id))->toBe([]);

    $this->artisan('cms:image-variants')->assertExitCode(0);
    expect(cmsCopiesWidths($id))->toBe([480, 960]);
});
