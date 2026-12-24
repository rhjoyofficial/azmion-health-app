<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Vite;
use Tests\Support\SiteFixtures;

/*
 * NFR-03: the head of a website page names the word files the page is about to load, so that they come with the scripts.
 * A hint and nothing more: the same files in the same language, no other file, and a page whose hint is missing works.
 */

beforeEach(function (): void {
    SiteFixtures::boot();
    SiteFixtures::content();
});

/** Adds the word files to the build of the tests, as Vite writes them, all or without the named ones. */
function earlyWordsBuild(string $mark, string ...$without): void
{
    SiteFixtures::build($mark);
    $path = public_path('build/manifest.json');
    $manifest = json_decode((string) file_get_contents($path), true);
    $signIn = 'resources/js/pages/patient/auth/sign-in.tsx';
    $manifest[$signIn] = ['file' => 'assets/sign-in.js', 'src' => $signIn, 'isEntry' => true];
    foreach (glob(lang_path('json/*/*.json')) ?: [] as $file) {
        [$name, $locale] = [basename(dirname($file)), basename($file, '.json')];
        if (! in_array($name, $without, true)) {
            $manifest["lang/json/{$name}/{$locale}.json"] = ['file' => "assets/{$name}-{$locale}.js", 'isDynamicEntry' => true];
        }
    }
    file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
}

/** @return list<string> the word files the page names, as `name-language` */
function earlyWordsOf(string $address): array
{
    preg_match_all('#<link rel="modulepreload"[^>]*href="/build/assets/([a-z_]+-(?:bn|en))\.js"#', (string) test()->get($address)->assertOk()->getContent(), $match);

    return $match[1];
}

/** @return list<string> */
function earlyWordsExpected(string $locale): array
{
    $names = json_decode((string) file_get_contents(resource_path('js/kit/i18n/site-words.json')), true);

    return array_map(fn (string $name): string => "{$name}-{$locale}", $names);
}

it('names each word file of the website once, in the language of the page only', function (string $locale): void {
    earlyWordsBuild('early-words');

    expect(earlyWordsExpected($locale))->toContain("site-{$locale}", "nav-{$locale}")
        ->and(earlyWordsOf("/{$locale}"))->toBe(earlyWordsExpected($locale))
        ->and(earlyWordsOf("/{$locale}/doctors"))->toBe(earlyWordsExpected($locale));
})->with(['bn', 'en']);

it('adds hints only: the page is otherwise the same, and no script starts from them', function (): void {
    $plain = (string) $this->get('/bn')->assertOk()->getContent();
    earlyWordsBuild('early-words');
    $hinted = (string) $this->get('/bn')->assertOk()->getContent();
    $same = fn (string $html): string => (string) preg_replace(['#\s*<link rel="modulepreload" as="script" href="/build/assets/[a-z_]+-bn\.js">#', '#-(?:a|early-words)\.(js|css)#', '#"version":"[^"]*"#', '#\s+#'], ['', '.$1', '', ' '], $html);

    expect($same($hinted))->toBe($same($plain))
        ->and($hinted)->not->toMatch('#<script[^>]*-bn\.js#')
        ->and(strlen($hinted) - strlen($plain))->toBeLessThan(1_200);
});

it('works without the word files in the build, and names those that are there', function (): void {
    expect(earlyWordsOf('/bn'))->toBe([]);

    earlyWordsBuild('early-words-part', 'nav');

    expect(earlyWordsOf('/bn'))->toBe(array_values(array_diff(earlyWordsExpected('bn'), ['nav-bn'])));
});

it('says nothing while the dev server runs', function (): void {
    earlyWordsBuild('early-words');
    $hot = storage_path('framework/testing/early-words-hot-'.getmypid());
    file_put_contents($hot, 'http://localhost:5173');
    Vite::useHotFile($hot);

    try {
        expect(earlyWordsOf('/bn'))->toBe([]);
    } finally {
        unlink($hot);
    }
});

it('carries the nonce of the answer on every hint, once the app has one', function (): void {
    earlyWordsBuild('early-words');
    Vite::useCspNonce('test-nonce');
    preg_match_all('#<link rel="modulepreload"[^>]*>#', (string) $this->get('/bn')->assertOk()->getContent(), $match);

    expect(count($match[0]))->toBeGreaterThanOrEqual(count(earlyWordsExpected('bn')) + 2)
        ->and(array_filter($match[0], fn (string $tag): bool => ! str_contains($tag, 'nonce="test-nonce"')))->toBe([]);
});

it('names no word file on a page outside the website', function (): void {
    earlyWordsBuild('early-words');

    expect(earlyWordsOf('/app/sign-in'))->toBe([]);
});
