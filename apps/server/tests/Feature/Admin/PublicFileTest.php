<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ContentFixtures;

/*
 * The two public picture routes (plan-WP-09 decisions 28 and 44, handed over by plan-WP-10 R5 and R13), served by
 * FileStore::servePublic() outside the `web` group: no session, no cookie, the limiter `media` counted per IP.
 * GET /brand/logo/{file}: only a logo a brand save has named (now or before), live, public-media, brand/{its id};
 * a year and `immutable`. GET /media/{file}: CMS originals only (LiveCmsImage: cms/images/{its own id}), a day,
 * never `immutable`. Anything else is a 404. 1,200 picture requests a minute per IP by default: request 1,201 is a
 * 429, and the pictures never spend the `public` bucket the JSON reads need.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
    $this->files = app(FileStore::class);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function publicFileLogo(): StoredFile
{
    return app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');
}

it('serves a logo a brand save named for a year, immutable, with the safe headers and no cookie', function (): void {
    $logo = publicFileLogo();
    ContentFixtures::nameLogo($logo->id);

    $response = $this->get("/brand/logo/{$logo->id}");

    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'")
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
    expect($response->streamedContent())->toBe($this->files->read($logo))
        ->and($response->headers->getCookies())->toBe([]);
});

it('keeps serving a logo that a brand save named before another logo replaced it', function (): void {
    $first = publicFileLogo();
    $second = publicFileLogo();
    ContentFixtures::nameLogo($first->id);
    ContentFixtures::nameLogo($second->id);

    $this->get("/brand/logo/{$first->id}")->assertOk();
    $this->get("/brand/logo/{$second->id}")->assertOk();
});

it('answers 404 for a logo no brand save named, a deleted one, a CMS picture, an unknown id or a text', function (Closure $id): void {
    $this->get('/brand/logo/'.$id())->assertNotFound();
})->with([
    'uploaded, never saved as the brand' => [fn (): string => publicFileLogo()->id],
    'named, then deleted' => [function (): string {
        $logo = publicFileLogo();
        ContentFixtures::nameLogo($logo->id);
        app(FileStore::class)->delete($logo, 'Gone');

        return $logo->id;
    }],
    'a CMS original' => [fn (): string => app(FileStore::class)->storeGenerated(ObjectPath::cmsImage(), ContentFixtures::png(), 'image/png')->id],
    'unknown' => [fn (): string => (string) Str::uuid7()],
    'a text' => [fn (): string => 'logo.png'],
]);

it('serves a live CMS original for a day, never immutable, with no cookie', function (): void {
    $picture = $this->files->storeGenerated(ObjectPath::cmsImage(), ContentFixtures::png(), 'image/png');

    $response = $this->get("/media/{$picture->id}");

    $response->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'")
        ->assertHeader('Cache-Control', 'max-age=86400, public');
    expect((string) $response->headers->get('Cache-Control'))->not->toContain('immutable')
        ->and($response->headers->getCookies())->toBe([]);
});

it('serves CMS originals only on /media: copies, other cms keys, logos, deleted rows and unknown ids are 404', function (Closure $id): void {
    $this->get('/media/'.$id())->assertNotFound();
})->with([
    'a live public-media row under cms/other/x' => [fn (): string => ContentFixtures::fileRow('cms/other/x')],
    'a WP-10 copy under cms-variants/{id}/w480' => [fn (): string => ContentFixtures::fileRow('cms-variants/'.Str::uuid7().'/w480')],
    'a saved logo' => [function (): string {
        $logo = publicFileLogo();
        ContentFixtures::nameLogo($logo->id);

        return $logo->id;
    }],
    'a deleted original' => [fn (): string => ContentFixtures::fileRow('cms/images/{id}', deleted: true)],
    'an original in another bucket' => [fn (): string => ContentFixtures::fileRow('cms/images/{id}', bucket: 'staging')],
    'unknown' => [fn (): string => (string) Str::uuid7()],
    'a text' => [fn (): string => '..%2Fetc'],
]);

it('registers both picture routes outside the web group on the limiter media', function (string $uri): void {
    $route = Route::getRoutes()->match(Request::create($uri));
    $middleware = $route->gatherMiddleware();

    expect($middleware)->toContain('throttle:media')
        ->and($middleware)->not->toContain('web')
        ->and($middleware)->not->toContain('throttle:public')
        ->and($middleware)->not->toContain('auth');
})->with(['/brand/logo/'.'0193b6f2-7c1a-7000-8000-000000000001', '/media/0193b6f2-7c1a-7000-8000-000000000001']);

it('allows 1,200 picture requests a minute per IP by default, refuses request 1,201, and leaves the public reads answering', function (): void {
    expect(app(SettingsService::class)->get('rate_limits.media'))->toBe([1200, 1]);
    $unknown = (string) Str::uuid7();

    for ($i = 1; $i <= 1200; $i++) {
        $status = $this->get($i % 2 === 0 ? "/media/{$unknown}" : "/brand/logo/{$unknown}")->getStatusCode();
        if ($status !== 404) {
            $this->fail("picture request {$i} answered {$status}");
        }
        if ($i === 61) {
            $this->getJson('/api/v1/meta/app-config')->assertOk();
        }
    }

    $refused = $this->get("/media/{$unknown}");
    $refused->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull()
        ->and($refused->headers->getCookies())->toBe([]);
    $this->getJson('/api/v1/meta/app-config')->assertOk();
});

it('counts the limiter media per IP: another address still gets its pictures', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.media', [2, 1], SettingScope::global(), 'Small window for the test');
    $unknown = (string) Str::uuid7();

    $this->get("/media/{$unknown}")->assertNotFound();
    $this->get("/media/{$unknown}")->assertNotFound();
    $this->get("/media/{$unknown}")->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get("/media/{$unknown}")->assertNotFound();

    expect(DB::table('files')->count())->toBe(0);
});
