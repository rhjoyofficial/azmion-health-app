<?php

declare(strict_types=1);

use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Web\Support\SiteLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/*
 * The services page, a CMS page, and the blocks every text of the website is made of (plan-WP-10 decisions 17, 20, 31, 32
 * and 40, lead decision T7): built key by key, links checked again, a picture that was taken back leaves nothing behind.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

/** The blocks of a live page `about` with these stored blocks, as the page sends them. */
function siteCmsBlocks(array $stored, array $cookies = []): array
{
    SiteFixturesCms::live('page', 'about', version: ['blocks' => $stored]);

    return SiteFixturesCms::props('/bn/about', $cookies)['blocks'];
}

// ----- the services page -----

it('shows every live service in the order of the editor, under the introduction', function (): void {
    SiteFixturesCms::live('page', 'services', version: ['title' => 'What we do', 'summary' => 'In short', 'blocks' => [CmsFixtures::paragraph('Intro.')]]);
    SiteFixturesCms::live('service', 'lab', entry: ['sort' => 2], version: ['title' => 'Lab', 'summary' => null, 'blocks' => [CmsFixtures::paragraph('Tests.')]]);
    SiteFixturesCms::live('service', 'video', entry: ['sort' => 1], version: ['title' => 'Video', 'summary' => 'By phone']);
    CmsFixtures::entry('service', 'draft', 'bn');

    $props = SiteFixturesCms::props('/bn/services');

    expect($props['intro'])->toBe(['title' => 'What we do', 'summary' => 'In short', 'blocks' => [CmsFixtures::paragraph('Intro.')]])
        ->and($props['services'])->toBe([
            ['slug' => 'video', 'title' => 'Video', 'summary' => 'By phone', 'blocks' => [CmsFixtures::paragraph('Text of version 2.')]],
            ['slug' => 'lab', 'title' => 'Lab', 'summary' => null, 'blocks' => [CmsFixtures::paragraph('Tests.')]],
        ])
        ->and($props['seo']['title'])->toBe('What we do')
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn/services')
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/services', 'en' => '/en/services']);
});

it('stands empty: no introduction, no service, a built-in title', function (): void {
    SiteFixturesCms::live('service', 'services', 'en', version: ['title' => 'A service of that name']);
    $props = SiteFixturesCms::props('/en/services');

    expect($props['intro'])->toBeNull()
        ->and(array_column($props['services'], 'slug'))->toBe(['services'])
        ->and($props['seo']['title'])->toBe('Services')
        ->and(SiteFixturesCms::props('/bn/services')['services'])->toBe([]);
});

// ----- a page -----

it('shows a page with exactly its props, its head and its twin', function (): void {
    SiteFixturesCms::live('page', 'about', 'bn', ['title' => 'About us', 'summary' => 'Who we are', 'seo' => ['title' => ' ', 'description' => 'For search']]);
    SiteFixturesCms::live('page', 'about', 'en');
    SiteFixturesCms::live('page', 'careers', 'bn');

    $props = SiteFixturesCms::props('/bn/about');
    $alone = SiteFixturesCms::props('/bn/careers');

    expect(array_keys(array_diff_key($props, array_flip(['errors', 'brand', 'prefs', 'auth', 'sampleMode']))))
        ->toEqualCanonicalizing(['site', 'seo', 'title', 'summary', 'blocks', 'doctorSignUpHref'])
        ->and([$props['title'], $props['summary'], $props['doctorSignUpHref']])->toBe(['About us', 'Who we are', null])
        ->and([$props['seo']['title'], $props['seo']['description'], $props['seo']['ogType']])->toBe(['About us', 'For search', 'website'])
        ->and($props['seo']['canonical'])->toBe(SiteFixtures::PUBLIC_URL.'/bn/about')
        ->and(array_column($props['seo']['alternates'], 'href'))->toBe([SiteFixtures::PUBLIC_URL.'/bn/about', SiteFixtures::PUBLIC_URL.'/en/about'])
        ->and($props['site']['languageHrefs'])->toBe(['bn' => '/bn/about', 'en' => '/en/about'])
        ->and($alone['seo']['alternates'])->toBe([])
        ->and($alone['site']['languageHrefs'])->toBe(['bn' => '/bn/careers', 'en' => '/en']);
});

it('offers the doctor sign-up on the page for doctors only, once its route exists (decision 29)', function (): void {
    SiteFixturesCms::live('page', 'for-doctors');
    SiteFixturesCms::live('page', 'about');
    $before = SiteFixturesCms::props('/bn/for-doctors')['doctorSignUpHref'];

    if (! Route::has(SiteLinks::DOCTOR_SIGN_UP_ROUTE)) {
        Route::get('/console/sign-up', fn (): string => '')->name(SiteLinks::DOCTOR_SIGN_UP_ROUTE);
        Route::getRoutes()->refreshNameLookups();
        expect($before)->toBeNull();
    }

    expect(SiteFixturesCms::props('/bn/for-doctors')['doctorSignUpHref'])->toBe('/console/sign-up')
        ->and(SiteFixturesCms::props('/bn/about')['doctorSignUpHref'])->toBeNull();
});

// ----- blocks -----

it('sends each block of the closed set as it is', function (): void {
    $stored = [
        ['type' => 'heading', 'level' => 3, 'text' => 'Heading'],
        ['type' => 'paragraph', 'spans' => [['text' => 'Bold', 'marks' => ['bold', 'italic']], ['text' => 'Link', 'href' => 'https://example.org/a?b=c#d']]],
        ['type' => 'list', 'ordered' => true, 'items' => [[['text' => 'One']], [['text' => 'Two', 'href' => 'tel:16263']]]],
        ['type' => 'faq', 'question' => 'Why?', 'answer' => [['text' => 'Because.', 'marks' => ['italic']]]],
        ['type' => 'callout', 'tone' => 'warning', 'spans' => [['text' => 'Careful']]],
        ['type' => 'button', 'label' => 'Doctors', 'href' => '/bn/doctors'],
        ['type' => 'divider'],
    ];

    expect(siteCmsBlocks($stored))->toBe($stored);
});

it('publishes no key a stored block has by accident', function (): void {
    $sent = siteCmsBlocks([
        ['type' => 'paragraph', 'note' => 'secret-1', 'spans' => [['text' => 'Text', 'comment' => 'secret-2']]],
        ['type' => 'faq', 'question' => 'Q', 'answer' => [['text' => 'A']], 'editor' => 'secret-3'],
        ['type' => 'divider', 'x' => 'secret-4'],
        ['type' => 'embed', 'html' => 'secret-5'],
        ['no' => 'type', 'x' => 'secret-6'],
    ]);

    expect($sent)->toBe([
        ['type' => 'paragraph', 'spans' => [['text' => 'Text']]],
        ['type' => 'faq', 'question' => 'Q', 'answer' => [['text' => 'A']]],
        ['type' => 'divider'],
    ]);
});

// width and height are the original's own (files.width_px, height_px); null for a picture whose size is not filled yet.
it('sends a picture with all its copies, small to large, and never its file id as a key', function (): void {
    $picture = CmsFixtures::liveImage()->id;
    $plain = CmsFixtures::liveImage()->id;
    SiteFixturesCms::pictureSize($picture, 1200, 700);
    SiteFixturesCms::pictureSize($plain, null, null);
    SiteFixtures::imageCopy($picture, 960, 300 * 1024);
    SiteFixtures::imageCopy($picture, 480, 30 * 1024);

    $sent = siteCmsBlocks([CmsFixtures::imageBlock($picture, 'A doctor', 'In Barguna'), CmsFixtures::imageBlock($plain, '')]);

    expect($sent)->toBe([
        ['type' => 'image', 'url' => "/media/{$picture}/960", 'width' => 1200, 'height' => 700, 'copies' => [
            ['url' => "/media/{$picture}/480", 'width' => 480], ['url' => "/media/{$picture}/960", 'width' => 960],
        ], 'alt' => 'A doctor', 'caption' => 'In Barguna', 'missing' => null],
        ['type' => 'image', 'url' => "/media/{$plain}", 'width' => null, 'height' => null, 'copies' => [], 'alt' => '', 'caption' => null, 'missing' => null],
    ])->and(SiteFixturesCms::props('/bn/about')['seo']['ogImage'])->toBe(SiteFixtures::PUBLIC_URL."/media/{$picture}/960");
});

it('sends in low data the smallest copy, or the original of a picture too narrow for copies, when it is small enough, else the alt text only', function (): void {
    SiteFixtures::setting('low_data.image_max_kb', 40);
    [$small, $large, $light, $heavy] = array_map(fn (): string => CmsFixtures::liveImage()->id, range(1, 4));
    SiteFixturesCms::pictureSize($small, 1200, 700);
    SiteFixturesCms::pictureSize($large, 1000, 500);
    SiteFixturesCms::pictureSize($light, 300, 200);
    SiteFixturesCms::pictureSize($heavy, 300, 200);
    SiteFixtures::imageCopy($small, 960, 90 * 1024);
    SiteFixtures::imageCopy($small, 480, 40 * 1024);
    SiteFixtures::imageCopy($large, 480, 40 * 1024 + 1);
    DB::table('files')->where('id', $light)->update(['size_bytes' => 40 * 1024]);
    DB::table('files')->where('id', $heavy)->update(['size_bytes' => 40 * 1024 + 1]);

    $sent = siteCmsBlocks([
        CmsFixtures::imageBlock($small, 'Small', 'Caption'), CmsFixtures::imageBlock($large, 'Large', 'Caption'),
        CmsFixtures::imageBlock($light, 'Light'), CmsFixtures::imageBlock($heavy, 'Heavy'),
    ], SiteFixturesCms::lowData());

    expect($sent)->toBe([
        ['type' => 'image', 'url' => "/media/{$small}/480", 'width' => 1200, 'height' => 700, 'copies' => [], 'alt' => 'Small', 'caption' => 'Caption', 'missing' => null],
        ['type' => 'image', 'url' => null, 'width' => null, 'height' => null, 'copies' => [], 'alt' => 'Large', 'caption' => 'Caption', 'missing' => 'low_data'],
        ['type' => 'image', 'url' => "/media/{$light}", 'width' => 300, 'height' => 200, 'copies' => [], 'alt' => 'Light', 'caption' => null, 'missing' => null],
        ['type' => 'image', 'url' => null, 'width' => null, 'height' => null, 'copies' => [], 'alt' => 'Heavy', 'caption' => null, 'missing' => 'low_data'],
    ]);

    // The copies, the bytes and the size of every picture of the page are one read, with and without low data.
    foreach ([SiteFixturesCms::lowData(), ['dorodi_low_data' => '0']] as $cookies) {
        $reads = SiteFixtures::queries(fn () => $this->withUnencryptedCookies($cookies)->get('/bn/about')->assertOk());
        // The menu asks about the files of the health videos; that is no picture.
        expect(array_filter($reads, fn (string $sql): bool => ! str_contains($sql, 'health_videos') && (str_contains($sql, '"files"') || str_contains($sql, 'FROM files') || str_contains($sql, 'JOIN files'))))->toHaveCount(1);
    }
});

it('takes back with a picture what it showed: no alt text, no caption, no address', function (array $cookies): void {
    $picture = CmsFixtures::liveImage()->id;
    SiteFixturesCms::pictureSize($picture, 1200, 700);
    SiteFixtures::imageCopy($picture, 480);
    DB::table('files')->where('id', $picture)->update(['deleted_at' => SiteFixturesCms::ago('1 minute')]);

    expect(siteCmsBlocks([CmsFixtures::imageBlock($picture, 'Rahima Begum at home', 'Rahima, 54')], $cookies))
        ->toBe([['type' => 'image', 'url' => null, 'width' => null, 'height' => null, 'copies' => [], 'alt' => '', 'caption' => null, 'missing' => 'gone']]);
    $answer = $this->get('/bn/about');
    expect((string) $answer->getContent())->not->toContain('Rahima')->not->toContain($picture);
})->with(['normal' => [[]], 'low data' => [['dorodi_low_data' => '1']]]);

it('sends no address into the parts of this site that are not for visitors (lead decision T7)', function (string $href): void {
    $sent = siteCmsBlocks([
        SiteFixturesCms::linked('Text stays', $href),
        ['type' => 'list', 'ordered' => false, 'items' => [[['text' => 'Item', 'href' => $href]]]],
        ['type' => 'faq', 'question' => 'Q', 'answer' => [['text' => 'Answer', 'href' => $href]]],
        ['type' => 'callout', 'tone' => 'info', 'spans' => [['text' => 'Note', 'href' => $href]]],
        ['type' => 'button', 'label' => 'Goes', 'href' => $href],
    ]);

    expect($sent)->toBe([
        CmsFixtures::paragraph('Text stays'),
        ['type' => 'list', 'ordered' => false, 'items' => [[['text' => 'Item']]]],
        ['type' => 'faq', 'question' => 'Q', 'answer' => [['text' => 'Answer']]],
        ['type' => 'callout', 'tone' => 'info', 'spans' => [['text' => 'Note']]],
    ]);
})->with([
    '/admin', '/admin/cms/pages', '/api/v1/cms/posts', '/dev/ui-kit', '/horizon', '/admin?x=1', '/admin#x', '/Admin/x',
    '/%61dmin/x', '/bn/../admin', '/bn/%2e%2e/admin', '/./admin', '/bn//..//../admin', '/index.php/admin',
    SiteFixtures::PUBLIC_URL.'/admin/x', 'https://WWW.dorodi-site.test/horizon', SiteFixtures::PUBLIC_URL.':443/api/v1',
    'a link the rule refuses' => 'javascript:alert(1)', 'a link of another site without a scheme' => '//evil.example/x',
]);

it('keeps every other link', function (string $href): void {
    expect(siteCmsBlocks([SiteFixturesCms::linked('Go', $href), ['type' => 'button', 'label' => 'Go', 'href' => $href]]))
        ->toBe([SiteFixturesCms::linked('Go', $href), ['type' => 'button', 'label' => 'Go', 'href' => $href]]);
})->with([
    '/bn/doctors', '/app/sign-in', '/administrator', '/bn/api', '/developers', SiteFixtures::PUBLIC_URL.'/bn/blog?topic=heart',
    'https://example.org/admin', 'mailto:help@example.org', 'tel:16263',
]);

it('stays under the ceiling of its page: five reads, and one more for all pictures of the page (decision 35)', function (string $address): void {
    foreach (['services', 'about'] as $slug) {
        SiteFixturesCms::live('page', $slug);
    }
    SiteFixturesCms::live('legal', 'privacy');
    for ($number = 1; $number <= 3; $number++) {
        SiteFixturesCms::live('service', "service-{$number}");
    }
    expect(count(SiteFixturesCms::pageReads($address)))->toBeLessThanOrEqual(5);

    $two = [CmsFixtures::imageBlock(CmsFixtures::liveImage()->id), CmsFixtures::imageBlock(CmsFixtures::liveImage()->id)];
    foreach (DB::table('cms_entries')->pluck('id') as $id) {
        $entry = CmsEntry::query()->findOrFail($id);
        CmsFixtures::publish($entry, CmsFixtures::version($entry, ['blocks' => $two]));
    }
    expect(count(SiteFixturesCms::pageReads($address)))->toBeLessThanOrEqual(6);
})->with(['/bn/services', '/bn/about', '/bn/legal/privacy']);
