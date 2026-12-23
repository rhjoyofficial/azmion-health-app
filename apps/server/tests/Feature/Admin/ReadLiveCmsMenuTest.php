<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Admin\Actions\ReadLiveCms;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CmsFixtures;
use Tests\Support\SiteFixtures;

/*
 * Two small reads that every page of the public website leans on (plan-WP-10 decisions 16, 19 and 31): which pages are
 * live, for the menu and the footer, and which small copies the pictures of a page have. Both run on every view, so
 * what they do not read is tested too.
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
});

/** A live entry of one language with this title and place in the order. */
function menuReadLive(string $kind, string $slug, string $locale = 'bn', int $sort = 0): void
{
    $entry = CmsFixtures::entry($kind, $slug, $locale, ['sort' => $sort]);
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));
}

it('lists the live entries of one kind and language with slug and title, in the order of the editor, then by slug', function (): void {
    menuReadLive('page', 'perks', sort: 2);
    menuReadLive('page', 'careers', sort: 1);
    menuReadLive('page', 'about', sort: 2);
    menuReadLive('page', 'about', 'en');
    menuReadLive('legal', 'privacy');

    expect(app(ReadLiveCms::class)->liveSlugs('page', 'bn'))->toBe([
        ['slug' => 'careers', 'title' => 'Title bn 1'],
        ['slug' => 'about', 'title' => 'Title bn 1'],
        ['slug' => 'perks', 'title' => 'Title bn 1'],
    ])->and(array_column(app(ReadLiveCms::class)->liveSlugs('page', 'en'), 'slug'))->toBe(['about'])
        ->and(array_column(app(ReadLiveCms::class)->liveSlugs('legal', 'bn'), 'slug'))->toBe(['privacy'])
        ->and(app(ReadLiveCms::class)->liveSlugs('faq', 'bn'))->toBe([]);
});

it('knows a draft, an archived page and a page of tomorrow as not live, and a due one as live with no job run', function (): void {
    CmsFixtures::entry('page', 'draft-page', 'bn');
    menuReadLive('page', 'old-page');
    DB::table('cms_entries')->where('slug', 'old-page')->update(['status' => 'archived']);
    $entry = CmsFixtures::entry('page', 'next-page', 'bn');
    CmsFixtures::schedule($entry, CmsFixtures::newest($entry), $this->clock->now()->addHour()->format('Y-m-d H:i:s.uP'));

    expect(app(ReadLiveCms::class)->liveSlugs('page', 'bn'))->toBe([]);

    $this->clock->advance('1 hour');

    expect(array_column(app(ReadLiveCms::class)->liveSlugs('page', 'bn'), 'slug'))->toBe(['next-page']);
});

it('shows the title that is live, not the one of a newer draft', function (): void {
    $entry = CmsFixtures::entry('page', 'about', 'bn');
    CmsFixtures::publish($entry, CmsFixtures::newest($entry));
    CmsFixtures::version($entry, ['title' => 'Not published yet']);

    expect(app(ReadLiveCms::class)->liveSlugs('page', 'bn'))->toBe([['slug' => 'about', 'title' => 'Title bn 1']]);
});

it('is one query that never reads the blocks of a page', function (): void {
    menuReadLive('page', 'about');

    $queries = SiteFixtures::queries(fn () => app(ReadLiveCms::class)->liveSlugs('page', 'bn'));

    expect($queries)->toHaveCount(1)
        ->and($queries[0])->not->toContain('blocks')->not->toContain('seo')->not->toContain('*');
});

it('gives the small copies of live pictures, small to large, in one query', function (): void {
    $two = CmsFixtures::liveImage()->id;
    $none = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($two, 960, 90000);
    SiteFixtures::imageCopy($two, 480, 30000);
    $copies = [];

    $queries = SiteFixtures::queries(function () use (&$copies, $two, $none): void {
        $copies = app(CmsImageCopies::class)->forFiles([$two, strtoupper($none), $two]);
    });

    expect($copies)->toEqualCanonicalizing([
        $two => [['width' => 480, 'bytes' => 30000], ['width' => 960, 'bytes' => 90000]],
        $none => [],
    ])->and($copies[$two])->toBe([['width' => 480, 'bytes' => 30000], ['width' => 960, 'bytes' => 90000]])
        ->and($queries)->toHaveCount(1);
});

it('leaves out a picture that was taken back, even when a copy of it is still there', function (): void {
    $gone = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($gone, 480);
    DB::table('files')->where('id', $gone)->update(['deleted_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);

    expect(app(CmsImageCopies::class)->forFiles([$gone]))->toBe([]);
});

it('does not count a copy that was deleted, a copy of another picture or an object with another name', function (): void {
    $image = CmsFixtures::liveImage()->id;
    $other = CmsFixtures::liveImage()->id;
    SiteFixtures::imageCopy($image, 480);
    SiteFixtures::imageCopy($image, 960);
    SiteFixtures::imageCopy($other, 640);
    DB::table('files')->where('object_key', "cms-variants/{$image}/w960")->update(['deleted_at' => $this->clock->now()->format('Y-m-d H:i:s.uP')]);
    DB::insert(
        'INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption)
         SELECT uuidv4(), bucket, ?, mime, 1, sha256, encryption FROM files WHERE id = ?',
        ["cms-variants/{$image}/w480/x", $image],
    );

    expect(app(CmsImageCopies::class)->forFiles([$image]))->toBe([$image => [['width' => 480, 'bytes' => 20000]]]);
});

it('asks nothing for no picture, and finds nothing for a word that is no id', function (): void {
    $found = null;

    expect(SiteFixtures::queries(function () use (&$found): void {
        $found = [app(CmsImageCopies::class)->forFiles([]), app(CmsImageCopies::class)->forFiles(['%', "x' OR 1=1"])];
    }))->toBe([])
        ->and($found)->toBe([[], []])
        ->and(app(CmsImageCopies::class)->forFiles([(string) Str::uuid()]))->toBe([]);
});
