<?php

declare(strict_types=1);

use App\Core\Settings\InvalidSettingValue;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Models\User;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Tests\Support\FactorsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The twelve website settings of plan-WP-10 decision 36: their defaults and their edges, saved the way an admin saves
 * them. SettingCatalogueTest counts them; this file shows that each edge holds.
 */

/** A good text for the health note. */
const SITE_HEALTH_NOTE = ['bn' => 'সাধারণ তথ্য।', 'en' => 'General information.'];

function siteSettingsBoot(): SettingsService
{
    TestClock::install('2027-01-15 06:00:00');
    test()->seed(SettingDefinitionSeeder::class);
    test()->actingAs(User::factory()->create());
    FactorsFixtures::allowSettings();

    return app(SettingsService::class);
}

it('starts with the values of the plan', function (string $key, mixed $default): void {
    expect(siteSettingsBoot()->get($key))->toEqual($default);
})->with([
    ['site.health_note_text', ['bn' => 'সাধারণ তথ্য, ব্যক্তিগত চিকিৎসা পরামর্শ নয়।', 'en' => 'General information, not personal medical advice.']],
    ['apps.android_store_url', ''],
    ['apps.ios_store_url', ''],
    ['site.posts_per_page', 10],
    ['site.doctors_per_page', 12],
    ['site.home_services', 3],
    ['site.home_doctors', 4],
    ['site.home_posts', 3],
    ['site.home_questions', 3],
    ['site.feeds_max_age_seconds', 300],
    ['site.image_widths', [480, 960]],
    ['site.post_topics_max', 3],
]);

it('takes the first and the last value of the range and refuses the next one', function (string $key, mixed $first, mixed $last, mixed $under, mixed $over): void {
    $settings = siteSettingsBoot();

    foreach ([$first, $last] as $good) {
        $settings->set($key, $good, SettingScope::global(), 'test');
        expect($settings->fresh($key))->toBe($good);
    }
    foreach ([$under, $over] as $bad) {
        expect(fn () => $settings->set($key, $bad, SettingScope::global(), 'test'))->toThrow(InvalidSettingValue::class);
    }
})->with([
    ['site.posts_per_page', 3, 48, 2, 49],
    ['site.doctors_per_page', 4, 48, 3, 49],
    ['site.home_services', 0, 12, -1, 13],
    ['site.home_doctors', 0, 12, -1, 13],
    ['site.home_posts', 0, 12, -1, 13],
    ['site.home_questions', 0, 12, -1, 13],
    ['site.feeds_max_age_seconds', 0, 86400, -1, 86401],
    ['site.post_topics_max', 1, 5, 0, 6],
    'widths: how many' => ['site.image_widths', [480], [160, 480, 960, 1920], [], [160, 320, 480, 960, 1920]],
    'widths: how wide' => ['site.image_widths', [160], [1920], [159], [1921]],
]);

it('holds the health note to 300 characters of plain text in each language', function (array $value, bool $good): void {
    $settings = siteSettingsBoot();
    $save = fn () => $settings->set('site.health_note_text', $value, SettingScope::global(), 'test');

    if ($good) {
        $save();
        expect($settings->fresh('site.health_note_text'))->toEqual($value);
    } else {
        expect($save)->toThrow(InvalidSettingValue::class);
    }
})->with([
    'a good text' => [SITE_HEALTH_NOTE, true],
    '300 Bangla characters' => [[...SITE_HEALTH_NOTE, 'bn' => str_repeat('ক', 300)], true],
    '301 characters in Bangla' => [[...SITE_HEALTH_NOTE, 'bn' => str_repeat('ক', 301)], false],
    '301 characters in English' => [[...SITE_HEALTH_NOTE, 'en' => str_repeat('a', 301)], false],
    'a line break' => [[...SITE_HEALTH_NOTE, 'en' => "Line one\nline two"], false],
    'a control character' => [[...SITE_HEALTH_NOTE, 'bn' => "ক\u{0085}খ"], false],
    'one language empty' => [[...SITE_HEALTH_NOTE, 'bn' => ' '], false],
]);

it('leaves the other bilingual texts as they were: no length rule for them', function (): void {
    $settings = siteSettingsBoot();
    $long = ['bn' => str_repeat('ক', 301), 'en' => str_repeat('a', 301)];

    $settings->set('videos.disclaimer_text', $long, SettingScope::global(), 'test');

    expect($settings->fresh('videos.disclaimer_text'))->toEqual($long);
});

it('asks for a fresh step-up before a store address changes, and not before a page size', function (string $key, mixed $value, bool $stepUp): void {
    SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['ADM']);
    $body = ['value' => $value, 'scope' => 'global', 'scopeId' => null, 'effectiveFrom' => null, 'expectedVersion' => 0, 'reason' => 'A test'];

    $answer = $this->putJson("/admin/settings/{$key}", $body);

    $stepUp ? $answer->assertForbidden()->assertJsonPath('code', 'step_up_required') : $answer->assertStatus(303);
})->with([
    ['apps.android_store_url', 'https://play.google.com/store/apps/details?id=com.azmion.dorodi', true],
    ['apps.ios_store_url', 'https://apps.apple.com/app/id1234567890', true],
    ['site.posts_per_page', 12, false],
]);
