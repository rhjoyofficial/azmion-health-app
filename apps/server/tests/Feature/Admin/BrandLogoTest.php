<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The logo upload of AD-38 (plan-WP-09 decision 25 as rebuilt on 18 Dec 2026): PNG only, at most 1 MB, each side 128
 * to 2048 px read from the header before decoding, never scaled; the bytes are sniffed, then re-encoded by the
 * base's ImageReencoder (no ancillary chunk, text or metadata survives) and only the re-encoded picture is stored, in
 * public-media under brand/{fileId}. A refusal is 422 with the words of its reason; image_unreadable (pixel data after
 * the picture, data after the end of the stream) asks to save the picture again. The route carries a fresh step-up
 * and the limiter `upload`: the request after the last allowed one is a 429 with Retry-After and writes no `files`
 * row. An uploaded logo is not public until a brand save names it (decision 28).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function brandLogoUpload(mixed $test, string $bytes, string $name = 'logo.png'): TestResponse
{
    return $test->post('/admin/brand/logo', ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json']);
}

it('stores the re-encoded PNG under brand/{id} in public-media and answers its id and a preview link', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $png = ContentFixtures::png(300, 200);
    // A text chunk before the pixels: a hidden payload the re-encode must drop.
    $withText = substr($png, 0, 33).ContentFixtures::chunk('tEXt', "Comment\0<script>alert(1)</script>").substr($png, 33);

    $answer = brandLogoUpload($this, $withText)->assertStatus(201)->json();

    $file = StoredFile::query()->findOrFail($answer['fileId']);
    $stored = app(FileStore::class)->read($file);
    expect($file->bucket->value)->toBe('public-media')
        ->and($file->object_key)->toBe("brand/{$file->id}")
        ->and($file->mime)->toBe('image/png')
        ->and($stored)->toStartWith("\x89PNG")
        ->and($stored)->not->toContain('tEXt')
        ->and($stored)->not->toContain('<script>')
        ->and(getimagesizefromstring($stored))->toMatchArray([0 => 300, 1 => 200])
        ->and($answer['url'])->toStartWith('data:image/png;base64,')
        ->and(base64_decode(substr($answer['url'], strlen('data:image/png;base64,')), true))->toBe($stored)
        ->and(DB::table('audit_logs')->where('action', 'brand.logo_uploaded')->where('subject_id', $file->id)->count())->toBe(1);

    // Not public until a brand save names it.
    $this->get("/brand/logo/{$file->id}")->assertNotFound();
    expect(app(SettingsService::class)->get('brand.logo_file'))->toBeNull();
});

it('refuses what is not a PNG logo of 128 to 2048 px, with the words of the reason, and stores nothing', function (Closure $bytes, string $words): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $response = brandLogoUpload($this, $bytes());

    $response->assertStatus(422)->assertJsonValidationErrors(['file']);
    expect($response->json('errors.file.0'))->toBe(Words::get($words))
        ->and(DB::table('files')->count())->toBe(0);
})->with([
    'an SVG' => [fn (): string => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="200" height="200"/></svg>', 'admin_brand.logo.refused'],
    'a JPEG' => [function (): string {
        $image = imagecreatetruecolor(256, 256);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }, 'admin_brand.logo.refused'],
    'a side below 128' => [fn (): string => ContentFixtures::png(127, 300), 'admin_brand.logo.too_small'],
    'a side above 2048' => [fn (): string => ContentFixtures::png(2049, 200), 'admin_brand.logo.too_large'],
    'a header that declares 30000 x 30000' => [fn (): string => "\x89PNG\r\n\x1A\n".ContentFixtures::chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 6, 0, 0, 0))
        .ContentFixtures::chunk('IDAT', (string) gzcompress(str_repeat("\0", 1000), 9)).ContentFixtures::chunk('IEND'), 'admin_brand.logo.too_large'],
    'pixel data that goes on after the picture' => [fn (): string => ContentFixtures::handPng(200, 200, extraPixels: str_repeat("\0", 50_000)), 'admin_errors.image_unreadable'],
    'data after the end of the stream' => [fn (): string => ContentFixtures::handPng(200, 200, afterStream: 'PK hidden archive'), 'admin_errors.image_unreadable'],
    'above 1 MB' => [fn (): string => ContentFixtures::handPng(200, 200, beforePixels: ContentFixtures::chunk('zTXt', random_bytes(1_100_000))), 'admin_brand.logo.refused'],
]);

it('refuses an upload without a file', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->postJson('/admin/brand/logo', [])->assertStatus(422)->assertJsonValidationErrors(['file']);
});

it('asks for a fresh step-up and lets only ADM upload', function (): void {
    SettingsFixtures::adminLogin(['ADM']);
    brandLogoUpload($this, ContentFixtures::png())->assertJsonPath('code', 'step_up_required');

    SettingsFixtures::adminLogin(['OPS'], stepUp: true);
    brandLogoUpload($this, ContentFixtures::png())->assertForbidden();

    expect(DB::table('files')->count())->toBe(0);
});

it('counts uploads against the limiter upload: the request after the last allowed one is a 429 and writes no file', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    app(SettingsService::class)->asSystem()->set('rate_limits.upload', [2, 60], SettingScope::global(), 'Small window for the test');

    brandLogoUpload($this, ContentFixtures::png())->assertStatus(201);
    brandLogoUpload($this, ContentFixtures::png())->assertStatus(201);
    $refused = brandLogoUpload($this, ContentFixtures::png());

    $refused->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull()
        ->and(DB::table('files')->count())->toBe(2);
});
