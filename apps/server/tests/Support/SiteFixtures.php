<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\TestClock;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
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
        'site.page' => ['/bn/about', 'website/cms-page'],
    ];

    /** The id of the public doctor content() makes. */
    public const string DOCTOR = '0193b6f2-7c1a-7000-8000-00000000d0c1';

    /** The page files of the website; written out, so these tests do not wait for the pages themselves. */
    private const array PAGE_FILES = [
        'home', 'services', 'faq', 'blog', 'post', 'legal-index', 'legal-page', 'legal-consent', 'cms-page', 'doctors', 'doctor', 'error',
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
     * that another branch still writes is not missed. Another $mark is another build.
     */
    public static function build(string $mark = 'a'): void
    {
        $folder = storage_path("framework/testing/site-build-{$mark}");
        if (! is_dir("{$folder}/build")) {
            mkdir("{$folder}/build", 0777, true);
        }

        $pages = array_map(fn (string $name): string => "resources/js/pages/website/{$name}.tsx", self::PAGE_FILES);
        $files = ['resources/js/app.tsx', 'resources/js/pages/error.tsx', 'resources/js/pages/auth/sign-in.tsx', ...$pages];
        $manifest = ['resources/css/app.css' => ['file' => "assets/app-{$mark}.css", 'src' => 'resources/css/app.css', 'isEntry' => true]];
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

        // ArrayDoctorWorld makes a new id each time; the addresses in PAGES need one that is known.
        Str::createUuidsUsing(fn () => Uuid::fromString(self::DOCTOR));
        try {
            $profile = ArrayDoctorWorld::profile('Test Doctor', null);
        } finally {
            Str::createUuidsNormally();
        }
        $directory = new ArrayDoctorDirectory(app(Clock::class));
        $directory->add($profile);
        app()->instance(PublicDoctorDirectory::class, $directory);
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
        return (string) preg_replace('/"url":"[^"]*"/', '"url":""', (string) $response->getContent());
    }
}
