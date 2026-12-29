<?php

declare(strict_types=1);

use App\Core\Ui\EarlyFiles;
use Illuminate\Support\Facades\Vite;
use Tests\Support\SiteFixtures;

/*
 * NFR-03: the head of a website page names the words and fonts the page is about to load, so that they come with the
 * scripts. A hint and nothing more: the same files in the same language, and a page whose hint is missing works.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
});

/** Adds the word files and the fonts to the build of the tests, as Vite writes them, all or without the named ones. */
function earlyFilesBuild(string $mark, string ...$without): void
{
    SiteFixtures::build($mark);
    $path = public_path('build/manifest.json');
    $manifest = json_decode((string) file_get_contents($path), true);
    $signIn = 'resources/js/pages/patient/auth/sign-in.tsx';
    $manifest[$signIn] = ['file' => 'assets/sign-in.js', 'src' => $signIn, 'isEntry' => true];
    if (! in_array('work-areas', $without, true)) {
        $manifest['resources/js/work-areas.ts'] = ['file' => 'assets/work-areas.js', 'isDynamicEntry' => true];
    }
    foreach (glob(lang_path('json/*/*.json')) ?: [] as $file) {
        [$name, $locale] = [basename(dirname($file)), basename($file, '.json')];
        if (! in_array($name, $without, true)) {
            $manifest["lang/json/{$name}/{$locale}.json"] = ['file' => "assets/{$name}-{$locale}.js", 'isDynamicEntry' => true];
        }
    }
    $fonts = ['inter-latin-wght-normal', 'inter-latin-ext-wght-normal'];
    foreach (['bengali', 'latin', 'latin-ext'] as $subset) {
        array_push($fonts, ...array_map(fn (int $weight): string => "hind-siliguri-{$subset}-{$weight}-normal", [400, 500, 600, 700]));
    }
    foreach ($fonts as $font) {
        $manifest["node_modules/.pnpm/fonts@5.3.1/files/{$font}.woff2"] = ['file' => "assets/{$font}-B-_oQOMI.woff2"];
    }
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
}

/** @return list<string> the word files the page names, as `name-language` */
function earlyFilesOf(string $address): array
{
    preg_match_all('#<link rel="modulepreload"[^>]*href="/build/assets/([a-z_]+-(?:bn|en))\.js"#', (string) test()->get($address)->assertOk()->getContent(), $match);

    return $match[1];
}

/**
 * @param  array<string, string>  $cookies
 * @return list<string> the fonts the page names, without the mark of the build; every tag as a font has to be asked for
 */
function earlyFilesFonts(string $address, array $cookies = []): array
{
    $html = (string) test()->call('GET', $address, cookies: $cookies)->assertOk()->getContent();
    preg_match_all('#<link rel="preload" as="font" type="font/woff2" crossorigin fetchpriority="low" href="/build/assets/([a-z0-9-]+?)-[\w-]{8}\.woff2">#', $html, $match);

    expect($match[1])->toHaveCount(substr_count($html, 'as="font"'));

    return $match[1];
}

/** @return list<string> */
function earlyFilesExpected(string $locale): array
{
    $names = json_decode((string) file_get_contents(resource_path('js/kit/i18n/site-words.json')), true);

    return array_map(fn (string $name): string => "{$name}-{$locale}", $names);
}

it('names each word file of the website once, in the language of the page only', function (string $locale): void {
    earlyFilesBuild('early-files');

    expect(earlyFilesExpected($locale))->toContain("site-{$locale}", "nav-{$locale}")
        ->and(earlyFilesOf("/{$locale}"))->toBe(earlyFilesExpected($locale))
        ->and(earlyFilesOf("/{$locale}/doctors"))->toBe(earlyFilesExpected($locale));
})->with(['bn', 'en']);

it('adds hints only: the page is otherwise the same, and no script starts from them', function (): void {
    $plain = (string) $this->get('/bn')->assertOk()->getContent();
    earlyFilesBuild('early-files');
    $hinted = (string) $this->get('/bn')->assertOk()->getContent();
    $same = fn (string $html): string => (string) preg_replace(['#\s*<link rel="(?:modulepreload" as="script" href="/build/assets/[a-z_]+-bn\.js"|preload" as="font"[^>]*)>#', '#-(?:a|early-files)\.(js|css)#', '#"version":"[^"]*"#', '#\s+#'], ['', '.$1', '', ' '], $html);

    expect($same($hinted))->toBe($same($plain))
        ->and($hinted)->not->toMatch('#<script[^>]*-bn\.js#')
        ->and(strlen($hinted) - strlen($plain))->toBeLessThan(2_400);
});

it('names the fonts of the language of the page, and none in low data', function (): void {
    earlyFilesBuild('early-files');
    expect(earlyFilesFonts('/bn'))->toBe([
        'hind-siliguri-bengali-400-normal', 'hind-siliguri-bengali-600-normal', 'hind-siliguri-bengali-700-normal',
        'hind-siliguri-latin-400-normal', 'hind-siliguri-latin-600-normal',
    ])
        ->and(earlyFilesFonts('/en'))->toBe(['inter-latin-wght-normal'])
        ->and(earlyFilesFonts('/bn', ['dorodi_low_data' => '1']))->toBe([])
        ->and(earlyFilesFonts('/app/sign-in'))->toBe([]);
});

it('works without the word files in the build, and names those that are there', function (): void {
    expect(earlyFilesOf('/bn'))->toBe([])->and(earlyFilesFonts('/bn'))->toBe([]);

    earlyFilesBuild('early-files-part', 'nav');

    expect(earlyFilesOf('/bn'))->toBe(array_values(array_diff(earlyFilesExpected('bn'), ['nav-bn'])));
});

it('says nothing while the dev server runs', function (): void {
    earlyFilesBuild('early-files');
    $hot = storage_path('framework/testing/early-files-hot-'.getmypid());
    file_put_contents($hot, 'http://localhost:5173');
    Vite::useHotFile($hot);

    try {
        expect(earlyFilesOf('/bn'))->toBe([])->and(earlyFilesFonts('/bn'))->toBe([]);
    } finally {
        unlink($hot);
    }
});

it('carries the nonce of the answer on every hint, once the app has one', function (): void {
    earlyFilesBuild('early-files');
    Vite::useCspNonce('test-nonce');
    preg_match_all('#<link rel="(?:modulepreload|preload)"[^>]*>#', (string) $this->get('/bn')->assertOk()->getContent(), $match);

    expect(count($match[0]))->toBeGreaterThanOrEqual(count(earlyFilesExpected('bn')) + 5 + 2)
        ->and(array_filter($match[0], fn (string $tag): bool => ! str_contains($tag, 'nonce="test-nonce"')))->toBe([]);
});

it('names no word file on a page outside the website', function (): void {
    earlyFilesBuild('early-files');

    expect(earlyFilesOf('/app/sign-in'))->toBe([]);
});

it('takes every address from the same place as the stylesheet, so that no file is loaded twice', function (string $before, bool $otherHost): void {
    earlyFilesBuild('early-files');
    config(['app.asset_url' => 'https://files.example.test']);
    if ($otherHost) {
        Vite::createAssetPathsUsing(fn (string $path): string => "https://files.example.test/{$path}");
    }
    $html = (string) $this->get('/bn')->assertOk()->getContent();
    preg_match('#<link rel="stylesheet"[^>]*href="([^"]*)site-early-files\.css"#', $html, $sheet);
    preg_match_all('#<link rel="preload" as="font"[^>]*href="([^"]*)hind-#', $html, $fonts);
    preg_match_all('#<link rel="modulepreload"[^>]*href="([^"]*/)[a-z_]+-bn\.js"#', $html, $words);

    expect($sheet[1])->toBe($before)
        ->and($fonts[1])->toBe(array_fill(0, 5, $before))
        ->and($words[1])->toBe(array_fill(0, count(earlyFilesExpected('bn')), $before));
})->with([
    'ASSET_URL set, which this app does not follow' => ['/build/assets/', false],
    'files on another host' => ['https://files.example.test/build/assets/', true],
]);

it('does not read the list of the build again: Vite holds it', function (): void {
    earlyFilesBuild('early-files');
    $first = earlyFilesFonts('/bn');
    file_put_contents(public_path('build/manifest.json'), '{}');

    expect($first)->toHaveCount(5)->and(EarlyFiles::fonts('bn', false))->toHaveCount(5);
});

it('names the list of the other areas on their pages, so that it comes with the scripts, and never on the website', function (): void {
    $link = '<link rel="modulepreload" as="script" href="/build/assets/work-areas.js">';
    earlyFilesBuild('early-lists');

    expect(substr_count((string) $this->get('/app/sign-in')->assertOk()->getContent(), $link))->toBe(1);
    foreach (['/bn', '/en', '/bn/doctors', '/en/faq'] as $address) {
        expect((string) $this->get($address)->assertOk()->getContent())->not->toContain('work-areas');
    }
    expect((string) $this->get('/bn/no-such-page')->assertNotFound()->getContent())->not->toContain('work-areas');
});

it('opens a page of another area when the build does not name the list', function (): void {
    earlyFilesBuild('early-no-lists', 'work-areas');

    expect((string) $this->get('/app/sign-in')->assertOk()->getContent())->not->toContain('work-areas');
});
