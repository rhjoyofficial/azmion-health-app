<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\Clock;
use App\Modules\Admin\Models\CmsEntry;
use Illuminate\Support\Facades\DB;

/** Helpers of the website tests of group A (plan-WP-10 round 2): live CMS texts and the props of a page. */
final class SiteFixturesCms
{
    /**
     * An entry whose newest version is live: published one hour ago, or at $at (a UTC time).
     *
     * @param  array<string, mixed>  $version  what the version says (title, summary, blocks, seo)
     * @param  array<string, mixed>  $entry  what the entry says (sort)
     */
    public static function live(string $kind, string $slug, string $locale = 'bn', array $version = [], array $entry = [], ?string $at = null): CmsEntry
    {
        $row = CmsFixtures::entry($kind, $slug, $locale, $entry);
        CmsFixtures::publish($row, $version === [] ? CmsFixtures::newest($row) : CmsFixtures::version($row, $version), $at ?? self::ago('1 hour'));

        return $row->refresh();
    }

    /** A UTC time before the clock's now, as the database takes it. */
    public static function ago(string $time): string
    {
        return app(Clock::class)->now()->sub($time)->format('Y-m-d H:i:s.uP');
    }

    /** A UTC time after the clock's now, as the database takes it. */
    public static function in(string $time): string
    {
        return app(Clock::class)->now()->add($time)->format('Y-m-d H:i:s.uP');
    }

    /**
     * The props of a page that answers 200.
     *
     * @param  array<string, string>  $cookies
     * @return array<string, mixed>
     */
    public static function props(string $address, array $cookies = []): array
    {
        $test = $cookies === [] ? test() : test()->withUnencryptedCookies($cookies);

        return SiteFixtures::page($test->get($address)->assertOk())['props'];
    }

    /**
     * The cookie of a visitor who saves data.
     *
     * @return array<string, string>
     */
    public static function lowData(): array
    {
        return ['dorodi_low_data' => '1'];
    }

    /**
     * The reads of a page view that go to the CMS, its topics, its pictures and the consent texts: what the ceilings of
     * plan-WP-10 decision 35 count (settings and brand come from their caches in production).
     *
     * @return list<string>
     */
    public static function pageReads(string $address): array
    {
        $queries = SiteFixtures::queries(fn () => test()->get($address)->assertOk());

        return array_values(array_filter($queries, fn (string $sql): bool => preg_match('/\b(cms_\w+|files|consent_\w+|doctors)\b/', $sql) === 1));
    }

    /** Writes the size kept with a stored picture; null and null: not filled yet. */
    public static function pictureSize(string $fileId, ?int $width, ?int $height): void
    {
        DB::table('files')->where('id', $fileId)->update(['width_px' => $width, 'height_px' => $height]);
    }

    /** @return array{type: string, spans: list<array<string, mixed>>} */
    public static function linked(string $text, string $href): array
    {
        return ['type' => 'paragraph', 'spans' => [['text' => $text, 'href' => $href]]];
    }

    /** @return array{type: string, question: string, answer: list<array{text: string}>} */
    public static function faq(string $question, string $answer = 'An answer.'): array
    {
        return ['type' => 'faq', 'question' => $question, 'answer' => [['text' => $answer]]];
    }
}
