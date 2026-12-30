<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Admin\Actions\DeleteCmsImage;
use App\Modules\Admin\Models\CmsTopic;
use App\Modules\Doctors\Models\DoctorQualification;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Education\Models\HealthVideoTopic;
use Illuminate\Support\Facades\DB;
use Tests\Support\CmsFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\DatabaseDoctorWorld;
use Tests\Support\FeeFixtures;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesCms;
use Tests\Support\SiteFixturesVideos as Videos;
use Tests\Support\SitePagesContract;

/*
 * Every page of the website against its props contract (types/site-pages.d.ts, types/site-videos.d.ts; plan-WP-10 decision
 * 39, lead decisions T4 and T6): the keys, the values, the ids that may be read in a body, and a world with marks in it
 * that no page may show. The real CMS, the real videos and the real doctors of WP-11 stand behind the pages. Anybody reads
 * these props.
 */

const SITE_CONTRACT_UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

/** Nobody outside may learn of these; siteContractMarks() hides one behind each. */
const SITE_CONTRACT_PHONES = ['+8801700999888', '+8801700999777'];

beforeEach(function (): void {
    Videos::boot();
    $this->withoutVite();
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);
    SiteFixtures::setting('site.posts_per_page', 1);
    SiteFixtures::setting('site.doctors_per_page', 1);
    SiteFixtures::setting('site.videos_per_page', 1);

    $editor = User::factory()->kind('staff')->withPhone(SITE_CONTRACT_PHONES[0])->create();
    DB::table('staff_profiles')->insert(['user_id' => $editor->id, 'display_name' => 'MARK-EDITOR', 'created_by' => $editor->id, 'updated_by' => $editor->id]);
    $topics = [SiteFixtures::topic('heart'), SiteFixtures::topic('mark-off', ['name_bn' => 'MARK-TOPIC', 'name_en' => 'MARK-TOPIC', 'is_active' => false])];

    foreach (['bn', 'en'] as $locale) {
        siteContractTexts($locale, $editor, $topics);
        siteContractVideos($locale);
    }
    siteContractDoctors();
    siteContractMarks();
});

afterEach(fn () => ContentFixtures::removeObjects());

/** A live picture with two copies, uploaded from a file whose name says something. */
function siteContractPicture(): string
{
    $picture = CmsFixtures::liveImage();
    SiteFixturesCms::pictureSize($picture->id, 1200, 700);
    SiteFixtures::imageCopy($picture->id, 480);
    SiteFixtures::imageCopy($picture->id, 960, 90_000);
    StoredFile::query()->findOrFail($picture->id)->forceFill(['original_name_enc' => 'MARK-FILE.png'])->save();

    return $picture->id;
}

/**
 * Every text the pages of one language show, written by the marked editor.
 *
 * @param  list<CmsTopic>  $topics
 */
function siteContractTexts(string $locale, User $editor, array $topics): void
{
    $live = fn (string $kind, string $slug, array $version = [], ?string $at = null) => SiteFixturesCms::live(
        $kind, $slug, $locale, ['edited_by' => $editor->id, ...$version], at: $at,
    );
    $span = ['text' => 'Bold words', 'marks' => ['bold', 'italic'], 'href' => 'https://example.org/more'];
    $gone = CmsFixtures::liveImage()->id;
    app(DeleteCmsImage::class)->handle($gone, 'MARK-REASON');
    $picture = siteContractPicture();

    // One block of each type, and a picture that was taken back.
    $live('page', 'about', ['summary' => null, 'blocks' => [
        ['type' => 'heading', 'level' => 3, 'text' => 'A heading'],
        ['type' => 'paragraph', 'spans' => [$span, ['text' => ' and plain ones']]],
        ['type' => 'list', 'ordered' => true, 'items' => [[$span], [['text' => 'Two']]]],
        SiteFixturesCms::faq('Why?'),
        ['type' => 'callout', 'tone' => 'warning', 'spans' => [$span]],
        CmsFixtures::imageBlock($picture, 'A clinic', 'In Barguna'),
        CmsFixtures::imageBlock($gone, 'Taken back'),
        ['type' => 'button', 'label' => 'Read more', 'href' => 'https://example.org'],
        ['type' => 'divider'],
    ]]);
    $live('page', 'home', ['blocks' => [CmsFixtures::imageBlock($picture)]]);
    $live('page', 'how-it-works', ['blocks' => [['type' => 'list', 'ordered' => true, 'items' => [[['text' => 'One']], [['text' => 'Two']]]]]]);
    foreach (['perks', 'services', 'for-doctors'] as $slug) {
        $live('page', $slug);
    }
    $live('service', 'video-visit');
    $live('faq', 'booking', ['blocks' => [SiteFixturesCms::faq('How?')]]);
    $live('legal', 'privacy');
    foreach (['first-post' => '2 days', 'second-post' => '1 day'] as $slug => $ago) {
        SiteFixtures::putTopics($live('post', $slug, ['blocks' => [CmsFixtures::imageBlock(siteContractPicture())]], SiteFixturesCms::ago($ago)), ...$topics);
    }
    ConsentDocument::query()->where('locale', $locale)->where('status', 'published')->update(['status' => 'retired']);
    ConsentDocument::factory()->published()->create(['key' => 'signup', 'version' => 9, 'title' => 'Terms', 'body' => "One.\n\nTwo.", 'locale' => $locale, 'signup_tick' => 1]);
}

function siteContractVideos(string $locale): void
{
    $topic = HealthVideoTopic::query()->where('key', 'heart')->first() ?? Videos::topic('heart');
    foreach ([1, 2] as $day) {
        $video = Videos::public(['topic_id' => $topic->id, 'language' => $locale, 'description' => 'Words.', 'published_at' => "2027-01-0{$day} 05:00:00+00"]);
        Videos::cover($video);
    }
}

/** Two listed doctors with all a profile can hold, by the rows of WP-11. */
function siteContractDoctors(): void
{
    $world = new DatabaseDoctorWorld;
    $speciality = Speciality::factory()->create();
    FeeFixtures::price($speciality->id, 500);
    foreach (['Rahima Khatun', 'Salma Akter'] as $hour => $name) {
        $doctor = $world->doctor([
            'full_name' => $name, 'sex' => 'female', 'bio_en' => 'Public words.', 'bio_bn' => 'সবার জন্য কথা।',
            'contact_phone' => SITE_CONTRACT_PHONES[1], 'photo_file_id' => CmsFixtures::liveImage()->id,
        ], app(Clock::class)->now()->addHours($hour + 1), $speciality);
        DoctorQualification::factory()->create(['doctor_id' => $doctor->id]);
        // The bio waits for a review; the live one stays.
        DB::table('doctors')->where('id', $doctor->id)->update(['pending_bio_en' => 'MARK-PENDING', 'pending_bio_bn' => 'MARK-PENDING']);
    }
    $world->doctor(['full_name' => 'MARK-HIDDEN-DOCTOR', 'is_bookable' => false], app(Clock::class)->now()->addMinutes(30), $speciality);
}

/** What stands in the tables and on no page. */
function siteContractMarks(): void
{
    foreach (['bn', 'en'] as $locale) {
        foreach (['page', 'post', 'service', 'faq', 'legal'] as $kind) {
            $marked = fn (string $slug) => CmsFixtures::version($entry = CmsFixtures::entry($kind, $slug, $locale), [
                'title' => 'MARK-TITLE', 'summary' => 'MARK-SUMMARY', 'blocks' => [SiteFixturesCms::faq('MARK-WORDS')],
            ]);
            $marked('mark-draft');
            CmsFixtures::schedule(($tomorrow = $marked('mark-tomorrow'))->entry, $tomorrow, SiteFixturesCms::in('1 day'));
            CmsFixtures::publish(($off = $marked('mark-off'))->entry, $off, SiteFixturesCms::ago('1 hour'));
            DB::table('cms_entries')->where('id', $off->entry_id)->update(['status' => 'draft']);
        }
        Videos::published(['language' => $locale, 'title' => 'Sample: MARK-PRIVATE']);
    }
    DB::table('health_videos')->update(['review_note' => 'MARK-NOTE']);
}

/** @return list<string> the ids of the doctors, or of the videos of one language, a visitor may see; oldest name or day first */
function siteContractPublic(string $table, ?string $locale = null): array
{
    return $table === 'doctors'
        ? DB::table('doctors')->where('is_bookable', true)->orderBy('full_name')->pluck('id')->all()
        : DB::table('health_videos')->where('is_public', true)->where('language', $locale)->orderBy('published_at')->pluck('id')->all();
}

/** @return array<string, string> every address the pages are held at => its component */
function siteContractAddresses(): array
{
    $addresses = [];
    foreach (['bn', 'en'] as $locale) {
        [$doctor] = siteContractPublic('doctors');
        [$first, $second] = siteContractPublic('health_videos', $locale);
        $addresses += array_map(fn (string $component): string => "website/{$component}", [
            "/{$locale}" => 'home', "/{$locale}/services" => 'services', "/{$locale}/faq" => 'faq', "/{$locale}/about" => 'cms-page',
            "/{$locale}/for-doctors" => 'cms-page', "/{$locale}/blog" => 'blog', "/{$locale}/blog?topic=heart&cursor=second-post" => 'blog',
            "/{$locale}/blog/first-post" => 'post', "/{$locale}/legal" => 'legal-index', "/{$locale}/legal/privacy" => 'legal-page',
            "/{$locale}/legal/consent" => 'legal-consent', "/{$locale}/doctors" => 'doctors', "/{$locale}/doctors?q=khatun&filter[sex]=female" => 'doctors',
            "/{$locale}/doctors/{$doctor}" => 'doctor', "/{$locale}/videos" => 'videos', "/{$locale}/videos?topic=heart&cursor={$second}" => 'videos',
            "/{$locale}/contact" => 'contact', "/{$locale}/contact?video={$first}" => 'contact', "/{$locale}/emergency" => 'emergency',
            "/{$locale}/videos/{$first}" => 'video', "/{$locale}/no-such-page" => 'error', "/{$locale}/blog/mark-draft" => 'error',
        ]);
    }

    return $addresses;
}

it('holds every page of the website to the contract, keys and values, in both languages, with and without low data', function (): void {
    $seen = [];
    foreach ([[], SiteFixturesCms::lowData()] as $cookies) {
        $this->unencryptedCookies = $cookies;
        foreach (siteContractAddresses() as $address => $component) {
            $page = SiteFixtures::page($this->get($address)->assertStatus($component === 'website/error' ? 404 : 200));

            expect($page['component'])->toBe($component, $address)
                ->and(SitePagesContract::problems($component, $page['props']))->toBe([], $address)
                ->and($page['props']['auth'])->toBe(['user' => null, 'permissions' => []]);
            $seen[$component] = true;
        }
    }

    // No page of the two types files is left out, and no page of the build is missing in them. Two pages stand in the same
    // folder and are no pages of the site: the notice of a frozen account and the objection to a number move.
    $files = array_map(fn (string $path): string => 'website/'.basename($path, '.tsx'), array_filter(
        glob(resource_path('js/pages/website/*.tsx')) ?: [], fn (string $path): bool => ! str_contains(basename($path), '.test.')
            && ! in_array(basename($path), ['freeze.tsx', 'number-move-object.tsx'], true),
    ));
    expect(array_keys($seen))->toEqualCanonicalizing(array_keys(SitePagesContract::components()))
        ->and(array_values($files))->toEqualCanonicalizing(array_keys(SitePagesContract::components()));
});

it('shows every part of every page in this world, so nothing is held to the contract while it is empty', function (): void {
    $home = SiteFixturesCms::props('/bn');
    $doctor = SiteFixturesCms::props('/bn/doctors/'.siteContractPublic('doctors')[0])['doctor'];
    $about = SiteFixturesCms::props('/bn/about')['blocks'];

    expect(array_keys($home, null, true))->toBe([])
        ->and(array_column($about, 'type'))->toBe(['heading', 'paragraph', 'list', 'faq', 'callout', 'image', 'image', 'button', 'divider'])
        ->and(array_column($about, 'missing'))->toBe([null, 'gone'])
        ->and(array_filter($doctor, fn (mixed $value): bool => $value === null || $value === []))->toBe([])
        ->and(SiteFixturesCms::props('/bn/doctors')['nextCursor'])->not->toBeNull()
        ->and(SiteFixturesCms::props('/bn/blog')['olderHref'])->not->toBeNull()
        ->and(SiteFixturesCms::props('/bn/videos')['olderCursor'])->not->toBeNull()
        ->and(SiteFixturesCms::props('/bn/blog/first-post')['topics'])->toHaveCount(1);
});

it('puts an id only where a public address needs it, and none of the marks anywhere', function (): void {
    $pictures = DB::table('files')->where('object_key', 'like', 'cms/images/%')->whereNull('deleted_at')->pluck('id')->all();
    $public = [...$pictures, ...siteContractPublic('doctors'), ...siteContractPublic('health_videos', 'bn'), ...siteContractPublic('health_videos', 'en')];
    $places = '~(/media/|/doctor-media/|/brand/logo/|/doctors/|/app/book/|/videos/|/media/video-covers/|/contact\?video=|"id":"|cursor=|"olderCursor":")\z~';
    $ids = 0;

    foreach (array_keys(siteContractAddresses()) as $address) {
        $answer = $this->get($address);
        $body = str_replace('\\/', '/', html_entity_decode((string) $answer->getContent()));
        // The cursors of the doctor list are read too, not only as they are written.
        $props = SiteFixtures::page($answer)['props'];
        foreach (['previousCursor', 'nextCursor'] as $cursor) {
            $body .= isset($props[$cursor]) ? '"id":"'.implode('"id":"', siteContractIds((string) base64_decode(strtr($props[$cursor], '-_', '+/')))) : '';
        }

        preg_match_all('~(.{0,24}?)('.SITE_CONTRACT_UUID.')~s', $body, $found, PREG_SET_ORDER);
        foreach ($found as [, $before, $id]) {
            expect($public)->toContain($id)
                ->and(preg_match($places, $before))->toBe(1, "{$before}{$id} on {$address}");
            $ids++;
        }
        foreach (['MARK-', 'mark-tomorrow', 'mark-off', ...SITE_CONTRACT_PHONES, substr(SITE_CONTRACT_PHONES[0], 3), substr(SITE_CONTRACT_PHONES[1], 3)] as $mark) {
            expect(str_contains($body, $mark))->toBeFalse("{$mark} on {$address}");
        }
    }

    expect($ids)->toBeGreaterThan(50);
});

/** @return list<string> */
function siteContractIds(string $text): array
{
    preg_match_all('~'.SITE_CONTRACT_UUID.'~', $text, $found);

    return $found[0];
}

it('finds a planted fault of each kind: a contract that passes everything proves nothing', function (string $component, string $address, Closure $plant, string $problem): void {
    $ids = ['{doctor}' => siteContractPublic('doctors')[0], '{video}' => siteContractPublic('health_videos', 'bn')[0]];
    $props = SiteFixtures::page($this->get(strtr($address, $ids)))['props'];
    expect(SitePagesContract::problems($component, $props))->toBe([]);

    $plant($props);

    expect(implode("\n", SitePagesContract::problems($component, $props)))->toContain($problem);
})->with([
    'a user in auth' => ['website/home', '/bn', function (array &$props): void {
        $props['auth']['user'] = ['id' => 7];
    }, 'SiteSharedProps.auth.user: {"id":7} is no null'],
    'a message carried over' => ['website/home', '/bn', function (array &$props): void {
        $props['errors'] = ['phone' => 'No.'];
    }, 'SiteSharedProps.errors'],
    'a sixth shared prop' => ['website/home', '/bn', function (array &$props): void {
        $props['notices'] = [];
    }, 'SiteHomePageProps: extra notices'],
    'the file id in a block' => ['website/cms-page', '/bn/about', function (array &$props): void {
        $props['blocks'][5]['fileId'] = 'x';
    }, 'SiteCmsPageProps.blocks[5]: SiteImageBlock: extra fileId'],
    'a block outside the closed set' => ['website/cms-page', '/bn/about', function (array &$props): void {
        $props['blocks'][] = ['type' => 'html', 'html' => '<b>'];
    }, 'SiteCmsPageProps.blocks[9]: no block of the closed set'],
    'an object where a word belongs' => ['website/cms-page', '/bn/about', function (array &$props): void {
        $props['title'] = ['text' => 'About', 'edited_by' => 7];
    }, 'SiteCmsPageProps.title: {"text":"About","edited_by":7} is no string'],
    'a moment where a day belongs' => ['website/post', '/bn/blog/first-post', function (array &$props): void {
        $props['publishedOn'] = '2027-01-13T06:00:00Z';
    }, 'SitePostPageProps.publishedOn: "2027-01-13T06:00:00Z" is not in the form'],
    'a free time with parts of a second' => ['website/doctor', '/bn/doctors/{doctor}', function (array &$props): void {
        $props['doctor']['nextFreeAt'] = '2027-01-15T07:00:00.000000Z';
    }, 'SiteDoctorPageProps.doctor.nextFreeAt'],
    'the sex of a doctor' => ['website/doctors', '/bn/doctors', function (array &$props): void {
        $props['doctors'][0]['doctor']['sex'] = 'female';
    }, 'SiteDoctorsPageProps.doctors[0].doctor: extra sex'],
    'a sex the form may not offer' => ['website/doctors', '/bn/doctors', function (array &$props): void {
        $props['options']['sexes'][] = 'other';
    }, 'SiteDoctorsPageProps.options.sexes[1]: "other" is no'],
    'a missing key' => ['website/error', '/bn/no-such-page', function (array &$props): void {
        unset($props['status']);
    }, 'SiteErrorPageProps: missing status'],
    'a status of its own' => ['website/error', '/bn/no-such-page', function (array &$props): void {
        $props['status'] = 403;
    }, 'SiteErrorPageProps.status: 403 is no 404 | 429 | 500 | 503'],
    'an empty value where the contract wants one' => ['website/video', '/bn/videos/{video}', function (array &$props): void {
        $props['healthNote'] = null;
    }, 'SiteVideoPageProps.healthNote: null is no string'],
]);
