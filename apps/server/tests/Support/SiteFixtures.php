<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\DoctorProfile;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsTopic;
use Carbon\CarbonInterface;
use Closure;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Ramsey\Uuid\Uuid;

/**
 * Shared helpers of the public website tests (plan-WP-10; written in round 1, one owner). A class and not Pest helper
 * functions, so every test file can use it. Each group of round 2 puts its own helpers in SiteFixtures<Group>.php.
 */
final class SiteFixtures
{
    /** The configured public address of the tests: a host no test request is sent to. */
    public const string PUBLIC_URL = 'https://www.dorodi-site.test';

    /** Every page of the website by route name, in one language; content() makes the rows they need. */
    public const array PAGES = [
        'site.home' => ['/bn', 'website/home'],
        'site.services' => ['/bn/services', 'website/services'],
        'site.faq' => ['/bn/faq', 'website/faq'],
        'site.blog' => ['/bn/blog', 'website/blog'],
        'site.blog.post' => ['/bn/blog/first-post', 'website/post'],
        'site.legal' => ['/bn/legal', 'website/legal-index'],
        'site.legal.consent' => ['/bn/legal/consent', 'website/legal-consent'],
        'site.legal.page' => ['/bn/legal/privacy', 'website/legal-page'],
        'site.doctors' => ['/bn/doctors', 'website/doctors'],
        'site.doctors.show' => ['/bn/doctors/'.self::DOCTOR, 'website/doctor'],
        'site.contact' => ['/bn/contact', 'website/contact'],
        'site.emergency' => ['/bn/emergency', 'website/emergency'],
        'site.page' => ['/bn/about', 'website/cms-page'],
    ];

    /** The id of the public doctor content() makes. */
    public const string DOCTOR = '0193b6f2-7c1a-7000-8000-00000000d0c1';

    /** The page files of the website; written out, so these tests do not wait for the pages themselves. */
    private const array PAGE_FILES = [
        'home', 'services', 'faq', 'blog', 'post', 'legal-index', 'legal-page', 'legal-consent', 'cms-page', 'doctors', 'doctor', 'error', 'contact', 'emergency',
    ];

    /** The clock, the settings, the public address and a front-end build. */
    public static function boot(string $at = '2027-01-15 06:00:00'): TestClock
    {
        $clock = TestClock::install($at);
        test()->seed(SettingDefinitionSeeder::class);
        config(['app.url' => self::PUBLIC_URL]);
        self::build();

        return $clock;
    }

    /**
     * A front-end build that needs no Node: a manifest that names every page, in a folder of its own that becomes the
     * public path. So @vite, the preload header and Inertia's version run as they do in production, and a page file
     * that another branch still writes is not missed. Another $mark is another build. Each test process has its own
     * folder: with a shared one the video tests, which add two pages, changed the version under a test of another process.
     */
    public static function build(string $mark = 'a'): void
    {
        $process = ParallelTesting::token() ?: 'single';
        $folder = storage_path("framework/testing/site-build-{$process}-{$mark}");
        if (! is_dir("{$folder}/build")) {
            mkdir("{$folder}/build", 0777, true);
        }

        $pages = array_map(fn (string $name): string => "resources/js/pages/website/{$name}.tsx", self::PAGE_FILES);
        $files = ['resources/js/app.tsx', 'resources/js/pages/error.tsx', 'resources/js/pages/auth/sign-in.tsx', ...$pages];
        $manifest = [];
        foreach (['app', 'site'] as $styles) {
            $manifest["resources/css/{$styles}.css"] = ['file' => "assets/{$styles}-{$mark}.css", 'src' => "resources/css/{$styles}.css", 'isEntry' => true];
        }
        foreach ($files as $file) {
            $manifest[$file] = ['file' => 'assets/'.basename($file, '.tsx')."-{$mark}.js", 'src' => $file, 'isEntry' => true];
        }
        file_put_contents("{$folder}/build/manifest.json", json_encode($manifest, JSON_THROW_ON_ERROR));

        app()->usePublicPath($folder);
    }

    /** The live rows behind self::PAGES, in both languages, and one public doctor. */
    public static function content(): void
    {
        foreach ([['page', 'about'], ['post', 'first-post'], ['legal', 'privacy']] as [$kind, $slug]) {
            foreach (CmsFixtures::pair($kind, $slug) as $entry) {
                CmsFixtures::publish($entry, CmsFixtures::newest($entry), app(Clock::class)->now()->subHour()->format('Y-m-d H:i:s.uP'));
            }
        }

        self::siteFakeDoctors();
    }

    /**
     * Binds a directory of $count public doctors and gives it back, so that a test can add more or read what was asked.
     * Their names and free times put them in the order they are made in ("Test Doctor", "Test Doctor 2", ...): the first
     * has the id self::DOCTOR and no free time while it is alone; of several, each is free one hour after the one before.
     */
    public static function siteFakeDoctors(int $count = 1): ArrayDoctorDirectory
    {
        $now = app(Clock::class)->now();
        $directory = new ArrayDoctorDirectory(app(Clock::class));
        for ($number = 1; $number <= $count; $number++) {
            $directory->add(self::doctor(
                self::doctorId($number),
                $number === 1 ? 'Test Doctor' : "Test Doctor {$number}",
                $count === 1 ? null : $now->addHours($number),
                $number,
            ));
        }
        app()->instance(PublicDoctorDirectory::class, $directory);

        return $directory;
    }

    /** The id of the doctor siteFakeDoctors() makes at this place; the first is self::DOCTOR. */
    public static function doctorId(int $number): string
    {
        return substr(self::DOCTOR, 0, -4).sprintf('%04x', hexdec(substr(self::DOCTOR, -4)) + $number - 1);
    }

    /**
     * A blog topic; $over changes its names, order or active flag.
     *
     * @param  array<string, mixed>  $over
     */
    public static function topic(string $slug, array $over = []): CmsTopic
    {
        return CmsTopic::factory()->create(['slug' => $slug, 'name_bn' => "বিষয় {$slug}", 'name_en' => "Topic {$slug}", ...$over]);
    }

    /** Puts topics on a post in this order, by the table: the first at place 1. Give both rows of a pair to do both. */
    public static function putTopics(CmsEntry $entry, CmsTopic ...$topics): void
    {
        foreach (array_values($topics) as $index => $topic) {
            DB::table('cms_entry_topics')->insert(['entry_id' => $entry->id, 'topic_id' => $topic->id, 'position' => $index + 1]);
        }
    }

    /** A stored small copy of a CMS picture as a row only (no object): this wide, this many bytes. */
    public static function imageCopy(string $fileId, int $width, int $bytes = 20000): void
    {
        DB::insert(
            "INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption)
             SELECT uuidv4(), bucket, ?, 'image/webp', ?, sha256, encryption FROM files WHERE id = ?",
            ["cms-variants/{$fileId}/w{$width}", $bytes, $fileId],
        );
    }

    /**
     * The SQL $read sends to the database, in order: for the query ceilings of decision 35 and for "selects no blocks".
     *
     * @return list<string>
     */
    public static function queries(Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $read();

            return array_values(array_column(DB::getQueryLog(), 'query'));
        } finally {
            DB::disableQueryLog();
        }
    }

    private static function doctor(string $id, string $name, ?CarbonInterface $nextFreeAt, int $number): DoctorProfile
    {
        // ArrayDoctorWorld makes a new id each time; the addresses in PAGES need one that is known.
        Str::createUuidsUsing(fn () => Uuid::fromString($id));
        try {
            return ArrayDoctorWorld::profile($name, $nextFreeAt, $number);
        } finally {
            Str::createUuidsNormally();
        }
    }

    /** Changes the value of a setting for the next request. */
    public static function setting(string $key, mixed $value): void
    {
        DB::table('setting_definitions')->where('key', $key)->update(['default_value' => json_encode($value, JSON_THROW_ON_ERROR)]);
        app(SettingsService::class)->forget([$key]);
    }

    /**
     * The Inertia page object of an answer, of a full load and of an in-page visit alike.
     *
     * @return array{component: string, props: array<string, mixed>, url: string, version: string|null}
     */
    public static function page(TestResponse $response): array
    {
        /** @var array{component: string, props: array<string, mixed>, url: string, version: string|null} */
        return $response->headers->has('X-Inertia') ? $response->json() : json_decode((string) json_encode($response->viewData('page')), true);
    }

    /**
     * The headers of an in-page visit from the current build.
     *
     * @return array<string, string>
     */
    public static function visit(): array
    {
        return ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html, application/xhtml+xml',
            'X-Inertia-Version' => (string) hash_file('xxh128', public_path('build/manifest.json'))];
    }

    /** The answer without the one thing that may differ between two 404 pages: Inertia's own `url` field. */
    public static function withoutUrl(TestResponse $response): string
    {
        return self::withoutToken((string) preg_replace('/"url":"[^"]*"/', '"url":""', (string) $response->getContent()));
    }

    /** Nor the token of the contact form, which is new in every page (plan-WP-15 decision 32). */
    public static function withoutToken(string $content): string
    {
        return (string) preg_replace('/"token":"[^"]*"/', '"token":""', $content);
    }
}
