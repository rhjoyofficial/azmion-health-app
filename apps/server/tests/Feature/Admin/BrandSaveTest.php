<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ObjectPath;
use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\BrandTokens;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The brand on AD-38 (plan-WP-09 decisions 10, 25 to 27; CR-12, FL-61). One save writes every changed `brand.*` key
 * (the five keys, the support phone included) through SettingsService::set() in ONE transaction, with one reason, a
 * fresh step-up and the brand version the page showed; brand_version = the number of brand `set` changes in force, so
 * a save of two keys moves it by two. The preview answers the CSS variables and every contrast pair and saves
 * nothing; a failing pair refuses the save on the server too. ADM only (admin.brand.set). The logo upload is
 * BrandLogoTest, the history BrandHistoryTest, the public logo PublicFileTest.
 */

const BRAND_PAGE_KEYS = ['values', 'brandVersion', 'tokenNames', 'contrast', 'write', 'actions'];

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
});

/** @param array<string, mixed> $change */
function brandBody(int $brandVersion, array $change = []): array
{
    return $change + [
        'nameEn' => 'Dorodi', 'nameBn' => 'দরদী', 'colourTokens' => BrandTokens::DESIGN, 'supportPhone' => 'Sample 09600-000000',
        'logoFileId' => null, 'brandVersion' => $brandVersion, 'reason' => 'Brand refresh',
    ];
}

/** @return list<array{key: string, reason: ?string}> */
function brandChanges(): array
{
    return DB::table('setting_changes')->where('key', 'like', 'brand.%')->orderBy('key')->get(['key', 'reason'])
        ->map(fn (object $row): array => ['key' => $row->key, 'reason' => $row->reason])->all();
}

it('shows AD-38 to ADM with the saved values, the version, the token names, the contrast pairs and the actions', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $response = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand');
    $response->assertOk();
    $props = $response->json('props');

    expect($response->json('component'))->toBe('admin/brand/index')
        ->and(array_keys(array_intersect_key($props, array_flip(BRAND_PAGE_KEYS))))->toEqualCanonicalizing(BRAND_PAGE_KEYS)
        ->and($props['values'])->toBe([
            'nameEn' => 'Dorodi', 'nameBn' => 'দরদী', 'logo' => null, 'colourTokens' => BrandTokens::DESIGN, 'supportPhone' => 'Sample 09600-000000',
        ])
        ->and($props['brandVersion'])->toBe(0)
        ->and($props['tokenNames'])->toBe(array_keys(BrandTokens::DESIGN))
        ->and($props['write'])->toBe(['stepUp' => true])
        ->and(collect($props['contrast'])->every(fn (array $pair): bool => array_keys($pair) === ['name', 'ratio', 'passes'] && $pair['passes'] === true))->toBeTrue()
        ->and(collect($props['contrast'])->pluck('name')->all())->toContain('text on surface', 'on_primary on primary', 'white on ai', 'primary/700 on surface')
        ->and($props['actions']['preview'])->toEndWith('/admin/brand/preview')
        ->and($props['actions']['uploadLogo'])->toEndWith('/admin/brand/logo')
        ->and($props['actions']['save'])->toEndWith('/admin/brand')
        ->and($props['actions']['history'])->toEndWith('/admin/brand/history');
});

it('lets only ADM open or change the brand', function (string $role): void {
    SettingsFixtures::adminLogin([$role], stepUp: true);

    $this->get('/admin/brand')->assertForbidden();
    $this->putJson('/admin/brand', brandBody(0, ['nameEn' => 'Other']))->assertForbidden();
    $this->postJson('/admin/brand/preview', brandBody(0))->assertForbidden();

    expect(brandChanges())->toBe([]);
})->with(['OPS', 'CE', 'FIN', 'ML']);

it('previews new colours: the CSS variables and every pair with its ratio, saving nothing', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $answer = $this->postJson('/admin/brand/preview', [
        'nameEn' => 'Dorodi', 'nameBn' => '', 'colourTokens' => ['primary' => '#6B3FA0', 'text' => '#CCCCCC'], 'logoFileId' => null,
    ])->assertOk()->json();

    $pairs = collect($answer['contrast'])->keyBy('name');
    expect($answer['cssVars']['--dorodi-primary-600'])->toBe('#6B3FA0')
        ->and($pairs['text on surface']['passes'])->toBeFalse()
        ->and($pairs['text on surface']['ratio'])->toBeLessThan(4.5)
        ->and($pairs['on_primary on primary']['passes'])->toBeTrue()
        ->and(brandChanges())->toBe([]);
});

it('says in the preview what a longer name costs, in the language of the reader, and saves it all the same', function (): void {
    $this->seed(NotificationTemplateSeeder::class);
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $body = ['nameEn' => 'Dorodi', 'nameBn' => 'স্বাস্থ্য বন্ধু বাংলাদেশ', 'colourTokens' => BrandTokens::DESIGN, 'logoFileId' => null];

    $warnings = $this->postJson('/admin/brand/preview', $body)->assertOk()->json('warnings');

    expect($warnings)->toHaveCount(1)->and($warnings[0])->toContain('booking.moved (2)')
        ->and($this->postJson('/admin/brand/preview', ['nameBn' => 'দরদী'] + $body)->assertOk()->json('warnings'))->toBe([]);
});

it('refuses a preview with an unknown token name, a colour that is not #RRGGBB or a short name', function (array $change, string $field): void {
    SettingsFixtures::adminLogin(['ADM']);

    $this->postJson('/admin/brand/preview', $change + ['nameEn' => 'Dorodi', 'nameBn' => '', 'colourTokens' => BrandTokens::DESIGN, 'logoFileId' => null])
        ->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'unknown token' => [['colourTokens' => ['background' => '#FFFFFF']], 'colourTokens'],
    'short hex' => [['colourTokens' => ['primary' => '#FFF']], 'colourTokens.primary'],
    'a css word' => [['colourTokens' => ['primary' => 'red; background: url(x)']], 'colourTokens.primary'],
    'one letter name' => [['nameEn' => 'D'], 'nameEn'],
    'a Bangla name of one letter' => [['nameBn' => 'দ'], 'nameBn'],
    'a name above 40' => [['nameEn' => str_repeat('a', 41)], 'nameEn'],
]);

it('saves the changed keys in one transaction with one reason, moving brand_version by the number of keys', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->putJson('/admin/brand', brandBody(0, ['nameEn' => 'Dorodi Care', 'supportPhone' => '09611-123456']))
        ->assertStatus(303)
        ->assertSessionHas('inertia.flash_data.toast');

    expect(brandChanges())->toBe([
        ['key' => 'brand.name_en', 'reason' => 'Brand refresh'],
        ['key' => 'brand.support_phone', 'reason' => 'Brand refresh'],
    ])
        ->and(app(SettingsService::class)->brandVersion())->toBe(2)
        ->and(app(SettingsService::class)->get('brand.name_en'))->toBe('Dorodi Care')
        ->and(app(SettingsService::class)->get('brand.support_phone'))->toBe('09611-123456');

    // The next page load carries the new brand and the stored version.
    $brand = $this->withUnencryptedCookie('locale', 'en')->withHeaders(SettingsFixtures::inertia())->get('/admin/brand')->json('props.brand');
    expect($brand['name_en'])->toBe('Dorodi Care')
        ->and($brand['version'])->toBe('2');
});

it('saves an empty Bangla name, and a save that changes nothing writes nothing', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->putJson('/admin/brand', brandBody(0))->assertStatus(303);
    expect(brandChanges())->toBe([]);

    $this->putJson('/admin/brand', brandBody(0, ['nameBn' => '']))->assertStatus(303);
    expect(app(SettingsService::class)->get('brand.name_bn'))->toBe('')
        ->and(app(SettingsService::class)->brandVersion())->toBe(1);
});

it('refuses a save from a page that showed an older brand version as stale_write', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $this->putJson('/admin/brand', brandBody(0, ['nameEn' => 'Dorodi Care']))->assertStatus(303);

    $this->putJson('/admin/brand', brandBody(0, ['supportPhone' => '09611-000000']))
        ->assertStatus(409)->assertJsonPath('code', 'stale_write');

    expect(app(SettingsService::class)->get('brand.support_phone'))->toBe('Sample 09600-000000')
        ->and(app(SettingsService::class)->brandVersion())->toBe(1);
});

it('asks for a fresh step-up before a save and writes nothing without it', function (): void {
    SettingsFixtures::adminLogin(['ADM']);

    $this->putJson('/admin/brand', brandBody(0, ['nameEn' => 'Dorodi Care']))->assertJsonPath('code', 'step_up_required');

    expect(brandChanges())->toBe([]);
});

it('refuses a save whose colours fail a contrast pair, even one check 14 does not list', function (array $tokens): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->putJson('/admin/brand', brandBody(0, ['colourTokens' => [...BrandTokens::DESIGN, ...$tokens]]))
        ->assertStatus(422)->assertJsonValidationErrors(['colourTokens']);

    expect(brandChanges())->toBe([]);
})->with([
    'text on surface' => [['text' => '#EEEEEE']],
    'primary/700 on surface (link)' => [['primary' => '#7FD0C6', 'on_primary' => '#000000']],
]);

it('rolls the whole save back when one key is refused inside it', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->putJson('/admin/brand', brandBody(0, ['nameEn' => 'Dorodi Care', 'supportPhone' => 'call us']))
        ->assertStatus(422)->assertJsonValidationErrors(['supportPhone']);

    expect(brandChanges())->toBe([])
        ->and(app(SettingsService::class)->get('brand.name_en'))->toBe('Dorodi');
});

it('refuses a support phone with a control character, a missing reason and a logo that is not a saved brand file', function (Closure $change, string $field): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);

    $this->putJson('/admin/brand', brandBody(0, $change()))->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(brandChanges())->toBe([]);
})->with([
    'a control character' => [fn (): array => ['supportPhone' => "09611\u{0000}123"], 'supportPhone'],
    'no reason' => [fn (): array => ['reason' => ''], 'reason'],
    'no brand version' => [fn (): array => ['brandVersion' => null], 'brandVersion'],
    'not a uuid' => [fn (): array => ['logoFileId' => '../etc'], 'logoFileId'],
    'a CMS picture' => [fn (): array => ['logoFileId' => ContentFixtures::fileRow('cms/images/{id}')], 'logoFileId'],
    'a deleted logo' => [fn (): array => ['logoFileId' => ContentFixtures::fileRow('brand/{id}', deleted: true)], 'logoFileId'],
    'a JPEG under brand/' => [fn (): array => ['logoFileId' => ContentFixtures::fileRow('brand/{id}', mime: 'image/jpeg')], 'logoFileId'],
    'a brand file in another bucket' => [fn (): array => ['logoFileId' => ContentFixtures::fileRow('brand/{id}', bucket: 'staging')], 'logoFileId'],
]);

it('saves an uploaded logo as the brand and puts its link into the shared brand', function (): void {
    SettingsFixtures::adminLogin(['ADM'], stepUp: true);
    $logo = app(FileStore::class)->storeGenerated(ObjectPath::brand(), ContentFixtures::png(), 'image/png');

    try {
        $this->putJson('/admin/brand', brandBody(0, ['logoFileId' => $logo->id]))->assertStatus(303);

        $props = $this->withHeaders(SettingsFixtures::inertia())->get('/admin/brand')->json('props');
        expect(app(SettingsService::class)->get('brand.logo_file'))->toBe($logo->id)
            ->and($props['values']['logo']['fileId'])->toBe($logo->id)
            ->and($props['values']['logo']['url'])->toEndWith("/brand/logo/{$logo->id}")
            ->and($props['brand']['logo_url'])->toEndWith("/brand/logo/{$logo->id}");

        // Back to the bundled mark: a null logo.
        $this->putJson('/admin/brand', brandBody(1, ['logoFileId' => null]))->assertStatus(303);
        expect(app(SettingsService::class)->get('brand.logo_file'))->toBeNull()
            ->and(app(SettingsService::class)->brandVersion())->toBe(2);
    } finally {
        ContentFixtures::removeObjects();
    }
});

it('refuses brand.logo_file for anything but a live PNG under brand/ in public-media, on every path (BrandLogoFile)', function (): void {
    $settings = app(SettingsService::class)->asSystem();
    $cms = ContentFixtures::fileRow('cms/images/{id}');

    expect(fn () => $settings->set('brand.logo_file', $cms, SettingScope::global(), 'Wrong file'))
        ->toThrow(InvalidSettingValue::class);

    $settings->set('brand.logo_file', ContentFixtures::fileRow('brand/{id}'), SettingScope::global(), 'Right file');
    $settings->set('brand.logo_file', null, SettingScope::global(), 'Bundled mark');

    expect(DB::table('setting_changes')->where('key', 'brand.logo_file')->count())->toBe(2);
});
