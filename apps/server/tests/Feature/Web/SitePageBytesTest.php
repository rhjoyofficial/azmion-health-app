<?php

declare(strict_types=1);

use App\Core\Settings\SettingsService;
use App\Core\Time\TestClock;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\ReviewPages;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * What a page of the seeded website costs a visitor in HTML and pictures, and what low data saves of it (FR-WEB-06,
 * plan-WP-10 decision 33, measure 2). Every picture is fetched as the browser fetches it, so the number is the bytes that
 * travel and a dead address fails here. Scripts, styles and fonts are weighed by the browser tests.
 */

beforeEach(function (): void {
    TestClock::install('2027-01-15 06:00:00');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->artisan('sample:seed')->assertExitCode(0);
    Videos::boot();
    // Vite keeps the list of files it read first in this process, and that one may not know the pages of the videos.
    $this->withoutVite();
});

afterEach(function (): void {
    Videos::removeObjects();
    ReviewPages::sweep();
});

/**
 * The addresses of the pictures the props name: of each one the largest copy a browser may choose. A doctor's card shows
 * the small photo, and in low data the initials (kit/display/doctor-card.tsx).
 *
 * @param  array<array-key, mixed>  $props
 * @return list<string>
 */
function sitePagePictures(array $props, bool $lowData): array
{
    $found = [];
    if (is_string($props['url'] ?? null) && is_array($props['copies'] ?? null)) {
        $found[] = $props['url'];
    }
    if (! $lowData && isset($props['bmdcNumber']) && (isset($props['photoSmallUrl']) || isset($props['photoUrl']))) {
        $found[] = $props['photoSmallUrl'] ?? $props['photoUrl'];
    }
    foreach ($props as $value) {
        $found = is_array($value) ? [...$found, ...sitePagePictures($value, $lowData)] : $found;
    }

    return array_values(array_unique($found));
}

/** @return array{html: int, pictures: list<int>} the bytes of one view of this page */
function sitePageBytes(string $address, bool $lowData): array
{
    $html = strlen((string) test()->call('GET', $address, cookies: $lowData ? ['dorodi_low_data' => '1'] : [])->assertOk()->getContent());
    $pictures = array_map(function (string $picture): int {
        $answer = test()->get($picture)->assertOk();

        return strlen($answer->baseResponse instanceof StreamedResponse ? $answer->streamedContent() : (string) $answer->getContent());
    }, sitePagePictures(Videos::props($address, $lowData), $lowData));

    return ['html' => $html, 'pictures' => $pictures];
}

// Measured on 24 Dec 2026, HTML and pictures in bytes, normal and low data: /bn 44,318 and 26,872; /en 40,839 and 23,393;
// /bn/videos 114,605 and 56,231 (12 and 10 covers); /en/videos 36,540 and 22,770.
it('costs a visitor in low data at least a quarter less, with no picture above the limit', function (): void {
    $limit = app(SettingsService::class)->int('low_data.image_max_kb') * 1024;

    foreach (['/bn', '/en', '/bn/videos', '/en/videos'] as $address) {
        $normal = sitePageBytes($address, false);
        $low = sitePageBytes($address, true);
        $sum = fn (array $bytes): int => $bytes['html'] + array_sum($bytes['pictures']);

        expect($normal['pictures'])->not->toBe([], $address)
            ->and($low['pictures'])->not->toBe([], $address)
            ->and(max($low['pictures']))->toBeLessThanOrEqual($limit, $address)
            ->and($sum($low))->toBeLessThanOrEqual((int) ($sum($normal) * 0.75), $address);
    }
});
