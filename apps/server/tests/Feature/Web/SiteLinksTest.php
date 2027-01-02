<?php

declare(strict_types=1);

use App\Core\Directory\EmptyDoctorDirectory;
use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Support\Facades\Route;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The links of the website into other work packages and its words (plan-WP-10 decision 29, lead decision T7). A wrong route
 * name shows no error: the link is just never there. So each name stands in one of two lists here, and the lists are held
 * against the route table.
 */

/** The names of routes that other work packages bring, and who brings them. Move a name to SITE_LINKS_LANDED when it exists. */
const SITE_LINKS_PENDING = [
    'PARTNERS_ROUTE' => 'WP-22', 'VERIFY_ROUTE' => 'WP-17',
];

/** Name => the sign by which this build shows that its work package is in. */
const SITE_LINKS_LANDED = [
    'DOCTOR_SIGN_UP_ROUTE' => 'the Doctors module binds the public doctor directory (WP-11)',
    'BOOK_ROUTE' => 'the page of a doctor leads to the booking of that doctor (WP-12a; SiteDoctorsTest)',
    'CONTACT_ROUTE' => 'the footer leads to the contact page (WP-15b; SiteFrameTest)',
    'EMERGENCY_ROUTE' => 'the footer leads to the emergency page (WP-15b; SiteFrameTest)',
    'VIDEOS_ROUTE' => 'the list of the public videos leads to the videos of a signed-in patient (WP-23b; SiteVideosTest)',
    'INSTANT_ROUTE' => 'the first page offers a doctor now (WP-12b; SiteHomeTest)',
];

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

/** @return array<string, string> every constant of SiteLinks that names a route => the name */
function siteLinksRoutes(): array
{
    return array_filter((new ReflectionClass(SiteLinks::class))->getConstants(), fn (mixed $value, string $name): bool => is_string($value) && str_ends_with($name, '_ROUTE'), ARRAY_FILTER_USE_BOTH);
}

it('knows the owner of every route the website waits for', function (): void {
    expect(array_keys(siteLinksRoutes()))->toEqualCanonicalizing([...array_keys(SITE_LINKS_PENDING), ...array_keys(SITE_LINKS_LANDED)]);
});

it('takes a name off the pending list when its route is there', function (string $constant): void {
    expect(SiteUrl::has(siteLinksRoutes()[$constant]))->toBeFalse('this route exists now: move it to SITE_LINKS_LANDED and look at the page that shows it');
})->with(array_keys(SITE_LINKS_PENDING));

it('finds the doctor sign-up as soon as the build has the doctors of WP-11', function (): void {
    // The website's own tests bind a fake; what counts is the binding of the build.
    $landed = ! app(PublicDoctorDirectory::class) instanceof EmptyDoctorDirectory;

    expect(SiteUrl::has(SiteLinks::DOCTOR_SIGN_UP_ROUTE))->toBe($landed);
});

it('shows a page of another work package in the footer once its route exists', function (string $constant, string $path, string $word): void {
    $name = siteLinksRoutes()[$constant];
    $hrefs = fn (): array => array_column(array_merge(...array_column(app(SiteLinks::class)->frame('en')['footer'], 'links')), 'href', 'labelKey');
    expect($hrefs())->not->toHaveKey($word);

    Route::get("{locale}/{$path}", fn (): string => '')->where('locale', 'bn|en')->name($name);
    Route::getRoutes()->refreshNameLookups();

    expect($hrefs()[$word] ?? null)->toBe("/en/{$path}");
})->with([
    ['PARTNERS_ROUTE', 'partners', 'nav.footer.partners'],
    ['VERIFY_ROUTE', 'verify', 'nav.footer.verify_rx'],
]);

it('sends only words that exist in both languages, and never a text in place of a word', function (): void {
    foreach (['how-it-works', 'for-doctors', 'perks', 'prices', 'about', 'careers'] as $slug) {
        SiteFixturesCms::live('page', $slug, version: ['title' => 'A title of an editor']);
    }
    foreach (['terms', 'privacy', 'refund'] as $slug) {
        SiteFixturesCms::live('legal', $slug);
    }
    foreach ([SiteLinks::PARTNERS_ROUTE => 'partners', SiteLinks::VERIFY_ROUTE => 'verify'] as $name => $path) {
        Route::get("{locale}/{$path}", fn (): string => '')->name($name);
    }
    Route::getRoutes()->refreshNameLookups();
    Videos::public();

    $frame = app(SiteLinks::class)->frame('bn');
    $keys = [...array_column($frame['menu'], 'labelKey'), ...array_column($frame['footer'], 'titleKey'), ...array_column(array_merge(...array_column($frame['footer'], 'links')), 'labelKey')];
    $words = array_map(fn (string $locale): array => json_decode((string) file_get_contents(lang_path("json/nav/{$locale}.json")), true), ['bn' => 'bn', 'en' => 'en']);

    // Every link there can be: 8 in the menu, 4 columns, 20 in the footer.
    expect($keys)->toHaveCount(32);
    foreach (array_unique($keys) as $key) {
        expect($key)->toMatch('/\A[a-z_.]+\z/')
            ->and(trim((string) ($words['bn'][$key] ?? '')))->not->toBe('', "{$key} has no Bangla word")
            ->and(trim((string) ($words['en'][$key] ?? '')))->not->toBe('', "{$key} has no English word");
    }
});

it('leads every link of the menu and the footer to a page that is there', function (): void {
    // The page files of the videos are not in the build of SiteFixtures.
    $this->withoutVite();
    foreach (['bn', 'en'] as $locale) {
        Videos::public(['language' => $locale]);
        foreach (['how-it-works', 'for-doctors', 'perks', 'about'] as $slug) {
            SiteFixturesCms::live('page', $slug, $locale);
        }
        SiteFixturesCms::live('legal', 'privacy', $locale);
        $frame = app(SiteLinks::class)->frame($locale);
        foreach ([...array_column($frame['menu'], 'href'), ...array_column(array_merge(...array_column($frame['footer'], 'links')), 'href')] as $href) {
            $this->get($href)->assertOk();
        }
    }
});
