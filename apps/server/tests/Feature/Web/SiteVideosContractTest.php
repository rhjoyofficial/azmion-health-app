<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\PagesContract;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The two video pages against their contract, types/site-videos.d.ts (plan-WP-10 decision 39, lead decisions T4 and T6): the
 * keys, the form of the values, which ids may be read in a body, and that nothing private is. Anybody reads these props.
 */

const SITE_VIDEOS_SHARED = ['errors', 'brand', 'prefs', 'auth', 'sampleMode'];

beforeEach(function (): void {
    $this->clock = Videos::boot();
    $this->withoutVite();
    SiteFixtures::setting('site.videos_per_page', 3);
    SiteFixtures::setting('system.sample_mode', false);
    SiteFixtures::setting('site.indexing_enabled', true);

    // Shown: four Bangla videos (a second page exists) and one English. Marked: everything nobody may learn of.
    $heart = Videos::topic('heart');
    $shown = ['bn' => [], 'en' => []];
    foreach (['bn' => 4, 'en' => 1] as $locale => $many) {
        for ($number = 1; $number <= $many; $number++) {
            $video = Videos::public(['topic_id' => $heart->id, 'language' => $locale, 'description' => 'Words.', 'published_at' => "2027-01-0{$number} 05:00:00+00"]);
            Videos::cover($video);
            $shown[$locale][] = $video->id;
        }
    }
    DB::table('health_video_topics')->insert(['key' => 'mark_off', 'name_bn' => 'MARK-TOPIC', 'name_en' => 'MARK-TOPIC', 'sort' => 9, 'is_active' => false]);
    $off = DB::table('health_video_topics')->where('key', 'mark_off')->value('id');
    $shown['en'][] = Videos::public(['topic_id' => $off, 'language' => 'en', 'published_at' => '2026-12-01 05:00:00+00'])->id;
    Videos::published(['topic_id' => $heart->id, 'title' => 'Sample: MARK-PRIVATE']);
    Videos::draft(['topic_id' => $heart->id, 'title' => 'Sample: MARK-DRAFT']);
    Videos::takeOff(Videos::public(['topic_id' => $heart->id, 'title' => 'Sample: MARK-TAKEN-OFF']));
    Videos::public(['topic_id' => $heart->id, 'title' => 'Sample: MARK-TOMORROW', 'published_at' => '2027-01-16 05:00:00+00']);
    DB::table('health_videos')->update(['review_note' => 'MARK-NOTE']);
    $this->shown = $shown;
    $this->staff = User::query()->where('account_kind', 'staff')->firstOrFail();
});

function siteVideosContract(): PagesContract
{
    return new PagesContract(['types/site-videos.d.ts', 'types/site-pages.d.ts', 'types/ui-kit.ts']);
}

/** @return array<string, string> every address of the two pages => its page type */
function siteVideosAddresses(): array
{
    $of = test()->shown;

    return [
        '/bn/videos' => 'SiteVideosPageProps',
        '/en/videos' => 'SiteVideosPageProps',
        '/bn/videos?topic=heart' => 'SiteVideosPageProps',
        "/bn/videos?cursor={$of['bn'][1]}" => 'SiteVideosPageProps',
        '/bn/videos?q=nothing-like-it' => 'SiteVideosPageProps',
        "/bn/videos/{$of['bn'][0]}" => 'SiteVideoPageProps',
        "/en/videos/{$of['en'][0]}" => 'SiteVideoPageProps',
    ];
}

it('sends exactly the keys of the contract, and the shared props of every website page', function (): void {
    foreach (siteVideosAddresses() as $address => $type) {
        $props = Videos::props($address);
        $shared = array_flip(SITE_VIDEOS_SHARED);

        expect(siteVideosContract()->mismatches($type, array_diff_key($props, $shared)))->toBe([], $address)
            ->and(siteVideosContract()->mismatches('SiteSharedProps', array_intersect_key($props, $shared)))->toBe([], $address)
            ->and($props['errors'])->toBe([])
            ->and($props['auth'])->toBe(['user' => null, 'permissions' => []]);
    }
});

it('sends the answer to a press in the form of the contract', function (): void {
    $play = Videos::press("/bn/videos/{$this->shown['bn'][0]}")->assertOk()->json('props.play');

    expect(siteVideosContract()->mismatches('SiteVideoPlay', $play))->toBe([])
        ->and($play['expiresAt'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/');
});

it('sends days as days and lengths as whole seconds', function (): void {
    $list = Videos::props('/bn/videos')['videos'];
    $page = Videos::props("/bn/videos/{$this->shown['bn'][0]}");

    foreach ([...$list, ...$page['more'], $page] as $video) {
        expect($video['publishedOn'])->toMatch('/\A\d{4}-\d{2}-\d{2}\z/')->and($video['seconds'])->toBeInt()->toBeGreaterThan(0);
    }
});

it('holds no id but those of public videos, each where its address needs it, and nothing private', function (): void {
    $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';
    $public = [...$this->shown['bn'], ...$this->shown['en']];

    foreach (array_keys(siteVideosAddresses()) as $address) {
        $body = str_replace('\\/', '/', html_entity_decode((string) $this->get($address)->assertOk()->getContent()));
        preg_match_all("~(.{0,24}?)({$uuid})~s", $body, $found, PREG_SET_ORDER);

        foreach ($found as [, $before, $id]) {
            expect($public)->toContain($id)
                ->and(preg_match('~(/videos/|/media/video-covers/|cursor=|"olderCursor":")\z~', $before))->toBe(1, "{$before}{$id} on {$address}");
        }
        expect($found !== [])->toBe(! str_contains($address, 'q='), $address)
            ->and($body)->not->toContain('MARK-')->not->toContain($this->staff->id);
    }
});
