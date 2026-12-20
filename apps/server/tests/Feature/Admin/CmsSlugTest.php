<?php

declare(strict_types=1);

use App\Core\Ui\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CmsFixtures;
use Tests\Support\SettingsFixtures;

/*
 * Slugs of website entries (plan-WP-09 decision 42): `^[a-z0-9]+(-[a-z0-9]+)*$`, at most 80 characters, never one of the
 * 26 reserved words (one list for every kind: 11 of WP-09 and 15 handed over by plan-WP-10, because the website gives
 * them fixed addresses under /{locale}/). `home` and `services` are NOT reserved: they have a meaning on the website.
 * Creating a slug makes its bn and en entries at once (POST /admin/cms/pages or /admin/cms/posts, AD-39 and AD-40).
 * Departure E-1: one slug names one entry among the four kinds read by GET /api/v1/cms/pages/{slug} (page, faq, legal,
 * service), so that address is never ambiguous; a post may share a slug with a page (its own address).
 */

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    SettingsFixtures::adminLogin(['CE']);
});

function cmsSlugCreate(mixed $test, string $kind, string $slug): TestResponse
{
    $type = $kind === 'post' ? 'posts' : 'pages';

    return $test->postJson("/admin/cms/{$type}", ['kind' => $kind, 'slug' => $slug, 'titleBn' => 'শিরোনাম', 'titleEn' => 'A title']);
}

it('refuses each of the 26 reserved words on create, for each of the five kinds', function (string $kind): void {
    expect(CmsFixtures::RESERVED)->toHaveCount(26)
        ->and(array_unique(CmsFixtures::RESERVED))->toHaveCount(26);

    foreach (CmsFixtures::RESERVED as $word) {
        $response = cmsSlugCreate($this, $kind, $word);

        $response->assertStatus(422)->assertJsonValidationErrors(['slug']);
        expect($response->json('errors.slug.0'))->toBe(Words::get('admin_cms.error.slug_reserved'));
    }

    expect(DB::table('cms_entries')->count())->toBe(0);
})->with(['page', 'faq', 'legal', 'post', 'service']);

it('accepts home and services for a page, and makes both languages with version 1', function (string $slug): void {
    cmsSlugCreate($this, 'page', $slug)->assertStatus(303);

    $rows = DB::table('cms_entries')->where('slug', $slug)->orderBy('locale')->get();
    expect($rows->pluck('locale')->all())->toBe(['bn', 'en'])
        ->and($rows->pluck('kind')->unique()->all())->toBe(['page'])
        ->and(DB::table('cms_entry_versions')->whereIn('entry_id', $rows->pluck('id'))->pluck('version')->all())->toBe([1, 1]);
})->with(['home', 'services']);

it('refuses a slug that breaks the pattern', function (string $slug): void {
    $response = cmsSlugCreate($this, 'page', $slug);

    $response->assertStatus(422)->assertJsonValidationErrors(['slug']);
    expect($response->json('errors.slug.0'))->toBe(Words::get('admin_cms.new.slug_error'))
        ->and(DB::table('cms_entries')->count())->toBe(0);
})->with([
    'capital letters' => 'Winter-Cough',
    'two dashes' => 'winter--cough',
    'a leading dash' => '-winter',
    'a trailing dash' => 'winter-',
    'an underscore' => 'winter_cough',
    'a space' => 'winter cough',
    'a slash' => 'winter/cough',
    'a dot' => 'winter.cough',
    'Bangla letters' => 'শীত',
    'empty' => '',
    '81 characters' => str_repeat('a', 81),
]);

it('accepts a slug of exactly 80 characters and digits with single dashes', function (string $slug): void {
    cmsSlugCreate($this, 'service', $slug)->assertStatus(303);

    expect(DB::table('cms_entries')->where('slug', $slug)->count())->toBe(2);
})->with([
    '80 characters' => str_repeat('a', 80),
    'digits and dashes' => 'covid-19-care-2027',
]);

it('refuses a slug that the same kind already uses', function (): void {
    cmsSlugCreate($this, 'faq', 'payments')->assertStatus(303);

    $response = cmsSlugCreate($this, 'faq', 'payments');

    $response->assertStatus(422)->assertJsonValidationErrors(['slug']);
    expect($response->json('errors.slug.0'))->toBe(Words::get('admin_cms.error.slug_taken'))
        ->and(DB::table('cms_entries')->where('slug', 'payments')->count())->toBe(2);
});

it('refuses a slug another of the four page kinds uses, and lets a post share it (departure E-1)', function (): void {
    cmsSlugCreate($this, 'legal', 'privacy')->assertStatus(303);

    foreach (['page', 'faq', 'service'] as $kind) {
        $response = cmsSlugCreate($this, $kind, 'privacy');
        $response->assertStatus(422)->assertJsonValidationErrors(['slug']);
        expect($response->json('errors.slug.0'))->toBe(Words::get('admin_cms.error.slug_taken'));
    }

    cmsSlugCreate($this, 'post', 'privacy')->assertStatus(303);
    expect(DB::table('cms_entries')->where('slug', 'privacy')->pluck('kind')->unique()->sort()->values()->all())->toBe(['legal', 'post']);
});
