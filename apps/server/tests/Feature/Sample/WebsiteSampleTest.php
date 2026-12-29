<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Admin\Models\CmsTopic;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;

/*
 * The sample website (plan-WP-10 decision 25): what a tester sees is not empty, is clearly sample, promises nothing, and
 * is gone after a reset, also when a topic of it was put on a real post.
 */

/** kind/slug of every entry this part writes, in both languages. */
const WEBSITE_SAMPLE_ENTRIES = [
    'faq/sample-booking-questions', 'faq/sample-privacy-questions', 'legal/privacy', 'legal/refund',
    'page/for-doctors', 'page/home', 'page/how-it-works', 'page/perks',
    'service/sample-health-worker', 'service/sample-lab-tests', 'service/sample-medicine', 'service/sample-video-consult',
];

/** Of AdminSample; this part only puts topics on the posts. */
const WEBSITE_SAMPLE_OLD_SLUGS = ['about', 'sample-questions', 'terms', 'sample-health-tips', 'sample-winter-care'];

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
});

afterEach(function (): void {
    ContentFixtures::removeObjects();
});

function websiteSampleSeed(): void
{
    test()->artisan('sample:seed')->assertExitCode(0);
}

function websiteSampleReset(): void
{
    test()->artisan('sample:reset')->expectsQuestion('This removes every sample row. Type RESET to continue', 'RESET')->assertExitCode(0);
}

/**
 * The pictures of the website and their copies; other parts of the sample store files too.
 *
 * @return Builder<StoredFile>
 */
function websiteSamplePictures(): Builder
{
    return StoredFile::query()->where('object_key', 'like', 'cms%');
}

/** @return array<string, int> */
function websiteSampleCounts(): array
{
    $counts = [];
    foreach (['cms_entries', 'cms_entry_versions', 'cms_topics', 'cms_entry_topics', 'files'] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

it('writes every text in both languages, live, marked Sample, the legal ones as drafts', function (): void {
    websiteSampleSeed();
    $entries = DB::table('cms_entries')->whereNotIn('slug', WEBSITE_SAMPLE_OLD_SLUGS)->orderBy('kind')->orderBy('slug')->orderBy('locale')->get();
    $titles = DB::table('cms_entry_versions')->whereIn('entry_id', $entries->pluck('id'))->pluck('title');

    expect($entries->map(fn (object $row): string => "{$row->kind}/{$row->slug}/{$row->locale}")->all())
        ->toBe(collect(WEBSITE_SAMPLE_ENTRIES)->flatMap(fn (string $entry): array => ["{$entry}/bn", "{$entry}/en"])->all())
        ->and($entries->pluck('status')->unique()->all())->toBe(['published'])
        ->and($entries->every(fn (object $row): bool => $row->is_legal_draft === ($row->kind === 'legal')))->toBeTrue()
        ->and($titles)->toHaveCount(24)
        ->and($titles->every(fn (string $title): bool => str_starts_with($title, 'Sample: ')))->toBeTrue();
});

it('promises nothing: no price, no hours, no number of anything', function (): void {
    websiteSampleSeed();
    $texts = DB::table('cms_entry_versions as v')->join('cms_entries as e', 'e.id', '=', 'v.entry_id')->whereNotIn('e.slug', WEBSITE_SAMPLE_OLD_SLUGS)
        ->selectRaw("v.title || ' ' || coalesce(v.summary, '') || ' ' || jsonb_path_query_array(v.blocks, '$.**.text')::text || jsonb_path_query_array(v.blocks, '$.**.question')::text AS words")->pluck('words');

    expect($texts)->toHaveCount(24);
    foreach ($texts as $words) {
        expect($words)->not->toMatch('/[0-9০-৯৳%]|\bTk\b|\bBDT\b|টাকায়|\bfree of charge\b|বিনামূল্যে|guarantee|গ্যারান্টি/iu');
    }
});

it('puts the same topics on both languages of a sample post, in the order of the editor', function (): void {
    websiteSampleSeed();
    $topics = DB::table('cms_entry_topics as et')->join('cms_entries as e', 'e.id', '=', 'et.entry_id')->join('cms_topics as t', 't.id', '=', 'et.topic_id')
        ->orderBy('e.slug')->orderBy('e.locale')->orderBy('et.position')->selectRaw("e.slug || '/' || e.locale || '/' || t.slug AS line")->pluck('line')->all();

    expect($topics)->toBe([
        'sample-health-tips/bn/sample-healthy-living', 'sample-health-tips/en/sample-healthy-living',
        'sample-winter-care/bn/sample-child-care', 'sample-winter-care/bn/sample-healthy-living',
        'sample-winter-care/en/sample-child-care', 'sample-winter-care/en/sample-healthy-living',
    ])->and(DB::table('cms_topics')->where('name_en', 'not like', 'Sample: %')->orWhere('name_bn', 'not like', 'Sample: %')->count())->toBe(0);
});

it('adds nothing on a second seed, keeps what an editor changed, and leaves nothing after a reset; then it seeds again', function (): void {
    $before = websiteSampleCounts();
    websiteSampleSeed();
    $seeded = websiteSampleCounts();
    $home = DB::table('cms_entries')->where('slug', 'home')->where('locale', 'bn');
    (clone $home)->update(['status' => 'archived']);
    websiteSampleSeed();

    expect(websiteSampleCounts())->toBe($seeded)->and($home->value('status'))->toBe('archived');

    websiteSampleReset();
    expect(websiteSampleCounts())->toBe($before);

    websiteSampleSeed();
    expect(websiteSampleCounts())->toBe($seeded)->and($home->value('status'))->toBe('published');
});

it('resets when a sample topic stands on a real post: the post stays with its own topic, the sample link goes', function (): void {
    websiteSampleSeed();
    $sample = CmsTopic::query()->where('slug', 'sample-child-care')->sole();
    $real = SiteFixtures::topic('heart');
    $post = CmsFixtures::entry('post', 'a-real-post', 'bn');
    SiteFixtures::putTopics($post, $sample, $real);

    websiteSampleReset();

    expect(DB::table('cms_entries')->pluck('slug')->all())->toBe(['a-real-post'])
        ->and(DB::table('cms_topics')->pluck('slug')->all())->toBe(['heart'])
        ->and(DB::table('cms_entry_topics')->where('entry_id', $post->id)->pluck('topic_id')->all())->toBe([$real->id]);
});

it('takes its photo and the copies of it away, and no other picture', function (): void {
    $other = CmsFixtures::liveImage();
    websiteSampleSeed();
    SiteFixtures::imageCopy($other->id, 480);

    websiteSampleReset();

    expect(websiteSamplePictures()->pluck('object_key')->all())->toEqualCanonicalizing(["cms-variants/{$other->id}/w480", $other->object_key]);
});

it('stores the small copies of its photo once, the smallest light enough for low data, and removes them', function (): void {
    websiteSampleSeed();
    $photo = StoredFile::query()->where('object_key', 'like', 'cms/images/%')->sole();
    $copies = app(CmsImageCopies::class)->forFiles([$photo->id])[$photo->id];

    // The photo is 1280 wide: no copy is wider.
    expect(array_column($copies, 'width'))->toBe([480, 960])
        ->and($copies[0]['bytes'])->toBeLessThanOrEqual(app(SettingsService::class)->int('low_data.image_max_kb') * 1024);

    websiteSampleSeed();
    expect(websiteSamplePictures()->count())->toBe(3);

    // A photo that is there without its copies gets them.
    StoredFile::query()->where('object_key', 'like', 'cms-variants/%')->toBase()->delete();
    websiteSampleSeed();
    expect(websiteSamplePictures()->count())->toBe(3);

    websiteSampleReset();
    expect(websiteSamplePictures()->count())->toBe(0);
});

it('keeps the size of its photo, and fills it for a photo that was stored without', function (): void {
    websiteSampleSeed();
    $size = fn (): array => (array) DB::table('files')->where('object_key', 'like', 'cms/images/%')->sole(['width_px', 'height_px']);
    expect($size())->toBe(['width_px' => 1280, 'height_px' => 720]);

    DB::table('files')->where('object_key', 'like', 'cms/images/%')->update(['width_px' => null, 'height_px' => null]);
    websiteSampleSeed();
    expect($size())->toBe(['width_px' => 1280, 'height_px' => 720]);
});

it('fills the website: a hero with its photo, three steps, services, questions and a post', function (): void {
    SiteFixtures::boot();
    websiteSampleSeed();

    foreach (['bn', 'en'] as $locale) {
        $home = SiteFixturesCms::props("/{$locale}");
        expect($home['hero']['headline'])->toStartWith('Sample: ')
            ->and($home['hero']['picture'])->not->toBeNull()
            ->and($home['howItWorks']['steps'])->toHaveCount(3)
            ->and($home['services']['items'])->not->toBe([])
            ->and($home['questions']['items'])->not->toBe([])
            ->and(array_column($home['posts']['items'], 'href'))->toBe(["/{$locale}/blog/sample-health-tips"])
            ->and($home['perks'])->not->toBeNull();
        foreach (['services', 'faq', 'blog', 'legal/privacy', 'legal/refund', 'for-doctors', 'how-it-works', 'perks', 'blog?topic=sample-healthy-living'] as $path) {
            $this->get("/{$locale}/{$path}")->assertOk();
        }
    }
});
