<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Core\Ui\BrandTokens;
use App\Modules\Foundation\Models\Role;
use App\Modules\Web\Http\Controllers\Api\AppConfigController;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ContentFixtures;

/*
 * GET /api/v1/meta/app-config (plan-WP-09 decisions 28 and 52, review R13): what every app reads before sign-in.
 * Public, throttle `public`, no session. The setting keys it may publish are an explicit allow-list,
 * AppConfigController::PUBLIC_KEYS, exactly the 15 keys of decision 28, each `is_sensitive = false`. Global values
 * only: a role override never shows. A strong ETag (SHA-256 of the body), If-None-Match answers 304, and
 * Cache-Control: no-cache (always revalidate).
 */

const APP_CONFIG_KEYS = [
    'brand.name_en', 'brand.name_bn', 'brand.logo_file', 'brand.colour_tokens', 'brand.support_phone',
    'lang.enabled', 'lang.patient_default', 'lang.staff_default', 'lang.digits', 'lang.number_grouping',
    'app.min_version', 'app_lock.background_seconds', 'ai.indicator', 'reviews.ratings_enabled', 'videos.enabled',
];

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    $this->seed(SettingDefinitionSeeder::class);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

it('publishes exactly the 15 keys of its allow-list, none of them sensitive', function (): void {
    $sensitive = DB::table('setting_definitions')->whereIn('key', APP_CONFIG_KEYS)->pluck('is_sensitive', 'key')->all();

    expect(AppConfigController::PUBLIC_KEYS)->toEqualCanonicalizing(APP_CONFIG_KEYS)
        ->and($sensitive)->toHaveCount(15)
        ->and(array_filter($sensitive))->toBe([]);
});

it('answers the brand, languages, versions, app lock and the public switches, from global values', function (): void {
    $body = $this->getJson('/api/v1/meta/app-config')->assertOk()->json();

    expect(array_keys($body))->toEqualCanonicalizing(['brand', 'lang', 'app', 'app_lock', 'switches'])
        ->and($body['brand'])->toBe([
            'name_en' => 'Dorodi', 'name_bn' => 'দরদী', 'logo_url' => null, 'colour_tokens' => BrandTokens::DESIGN,
            'support_phone' => 'Sample 09600-000000', 'brand_version' => 0,
        ])
        ->and(array_keys($body['lang']))->toEqualCanonicalizing(['enabled', 'patient_default', 'staff_default', 'digits', 'number_grouping'])
        ->and(array_keys($body['app']))->toEqualCanonicalizing(['min_version', 'latest'])
        ->and($body['app']['min_version'])->toBe(app(SettingsService::class)->get('app.min_version'))
        ->and($body['app']['latest'])->toBe([])
        ->and($body['app_lock'])->toBe(['background_seconds' => 60])
        ->and(array_keys($body['switches']))->toEqualCanonicalizing(['ai_indicator', 'reviews_ratings_enabled', 'videos_enabled']);
});

it('shows the English name when the Bangla name is empty, the logo link and the version of saved brand changes', function (): void {
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');
    $settings = app(SettingsService::class)->asSystem();
    $settings->set('brand.name_bn', '', SettingScope::global(), 'Bangla name cleared');
    $settings->set('brand.logo_file', $logo->id, SettingScope::global(), 'Logo');

    $brand = $this->getJson('/api/v1/meta/app-config')->assertOk()->json('brand');

    expect($brand['name_bn'])->toBe('Dorodi')
        ->and($brand['logo_url'])->toStartWith('http')->toEndWith("/brand/logo/{$logo->id}")
        ->and($brand['brand_version'])->toBe(2);
});

it('sends the colour tokens after the safe fallback', function (): void {
    // Passes check 14 (its five pairs) but fails the link pair primary/700 on surface, which safe() also checks.
    $stored = [...BrandTokens::DESIGN, 'primary' => '#7FD0C6', 'on_primary' => '#000000'];
    app(SettingsService::class)->asSystem()->set('brand.colour_tokens', $stored, SettingScope::global(), 'Light primary');

    expect($this->getJson('/api/v1/meta/app-config')->json('brand.colour_tokens'))
        ->toBe(BrandTokens::fromSetting($stored)->safe()->values())
        ->not->toBe(BrandTokens::fromSetting($stored)->values());
});

it('never shows a role override of the app lock', function (): void {
    $role = Role::factory()->create();
    app(SettingsService::class)->asSystem()->set('app_lock.background_seconds', 5, SettingScope::role($role->id), 'Short lock for this role');

    expect($this->getJson('/api/v1/meta/app-config')->json('app_lock.background_seconds'))->toBe(60);
});

it('adds the newest app_versions row per app and platform', function (): void {
    // spec/02: app IN ('patient_app','doctor_app') and UNIQUE (app, platform), so a pair has one row; a release updates it.
    foreach ([['patient_app', 'android', '1.0.0', '2027-01-01 00:00:00'], ['doctor_app', 'ios', '0.9.0', '2027-01-05 00:00:00']] as [$app, $platform, $latest, $at]) {
        DB::table('app_versions')->insert(['id' => (string) Str::uuid7(), 'app' => $app, 'platform' => $platform, 'latest_version' => $latest,
            'min_supported_version' => '0.1.0', 'store_url' => null, 'created_at' => $at, 'updated_at' => $at]);
    }
    expect($this->getJson('/api/v1/meta/app-config')->json('app.latest.patient_app.android.latest_version'))->toBe('1.0.0');

    DB::table('app_versions')->where('app', 'patient_app')->where('platform', 'android')
        ->update(['latest_version' => '1.2.0', 'updated_at' => '2027-01-10 00:00:00']);

    $latest = $this->getJson('/api/v1/meta/app-config')->json('app.latest');

    expect(array_keys($latest))->toEqualCanonicalizing(['patient_app', 'doctor_app'])
        ->and($latest['patient_app']['android']['latest_version'])->toBe('1.2.0')
        ->and($latest['doctor_app']['ios']['latest_version'])->toBe('0.9.0')
        ->and(array_keys($latest['patient_app']['android']))->toEqualCanonicalizing(['latest_version', 'min_supported_version', 'store_url']);
});

it('carries a strong ETag of the body, answers 304 to it, and always asks to revalidate', function (): void {
    $response = $this->getJson('/api/v1/meta/app-config')->assertOk();
    $etag = (string) $response->headers->get('ETag');

    expect($etag)->toBe('"'.hash('sha256', (string) $response->getContent()).'"')
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-cache');

    $again = $this->getJson('/api/v1/meta/app-config', ['If-None-Match' => $etag]);
    $again->assertStatus(304);
    expect($again->getContent())->toBe('');

    // The test client left its marked HTTP request bound; asSystem() refuses inside one by design (R23).
    app()->instance('request', Request::create('/'));
    app(SettingsService::class)->asSystem()->set('brand.support_phone', '09611-123456', SettingScope::global(), 'New number');
    $this->getJson('/api/v1/meta/app-config', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('brand.support_phone', '09611-123456');
});

it('is a public route on the limiter public, with no session and no cookie', function (): void {
    $route = Route::getRoutes()->match(Request::create('/api/v1/meta/app-config'));
    $response = $this->get('/api/v1/meta/app-config');

    expect($route->gatherMiddleware())->toContain('throttle:public')
        ->and($route->gatherMiddleware())->not->toContain('auth')
        ->and($response->headers->getCookies())->toBe([]);
});
