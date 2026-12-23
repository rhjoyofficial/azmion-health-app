<?php

declare(strict_types=1);

use App\Modules\Education\Actions\ReadPublicVideos;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiteFixtures;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * The public video pages read through the index built for them (plan-WP-10 "Database first"): the very queries the reader
 * sends are explained, not copies of them. The tables are near empty in a test, so sequential scans and sorts are switched
 * off for this transaction and the plan shows which index the query CAN use (as in IndexUseTest).
 */

beforeEach(function (): void {
    $this->clock = SiteFixtures::boot();
    $heart = Videos::topic('heart')->id;
    for ($number = 1; $number <= 4; $number++) {
        $this->video = Videos::public(['topic_id' => $heart, 'published_at' => "2027-01-0{$number} 05:00:00+00"]);
    }
    // Private ones, so that the public ones are few.
    for ($number = 1; $number <= 4; $number++) {
        Videos::published(['topic_id' => $heart]);
    }
});

/** The plans of every query on the videos that $read sends. */
function videoPlans(Closure $read): array
{
    $sent = [];
    DB::listen(function ($query) use (&$sent): void {
        if (str_contains($query->sql, 'health_videos')) {
            $sent[] = [$query->sql, $query->bindings];
        }
    });
    $read(app(ReadPublicVideos::class));
    $sent = array_values($sent);
    foreach (['health_videos', 'health_video_renditions', 'health_video_topics', 'files'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_sort = off');

    return array_map(
        fn (array $query): string => implode("\n", array_column(DB::select('EXPLAIN '.$query[0], $query[1]), 'QUERY PLAN')),
        array_filter($sent, fn (array $query): bool => ! str_starts_with($query[0], 'EXPLAIN')),
    );
}

it('reads the list, the menu question and the sitemap from the index of the public videos', function (Closure $read): void {
    $plans = videoPlans(fn (ReadPublicVideos $videos) => $read($videos, $this->video->id));

    expect($plans)->toHaveCount(1)
        ->and($plans[0])->toContain('health_videos_public_index');
})->with([
    'any' => [fn (ReadPublicVideos $videos) => $videos->any('bn')],
    'the first page' => [fn (ReadPublicVideos $videos) => $videos->list('bn', null, null, null, 12)],
    'a later page' => [fn (ReadPublicVideos $videos, string $id) => $videos->list('bn', null, null, $id, 12)],
    'the sitemap' => [fn (ReadPublicVideos $videos) => $videos->sitemapEntries('bn')],
]);

it('reads the first page in the order of the index, without sorting', function (): void {
    $plans = videoPlans(fn (ReadPublicVideos $videos) => $videos->list('bn', null, null, null, 12));

    expect($plans[0])->not->toContain('Sort');
});

it('finds one video, one file and one cover by their own indexes', function (): void {
    $file = Videos::fileIdOf($this->video);

    $find = videoPlans(fn (ReadPublicVideos $videos) => $videos->find($this->video->id, 'bn'));
    $play = videoPlans(fn (ReadPublicVideos $videos) => $videos->playable($file));
    $cover = videoPlans(fn (ReadPublicVideos $videos) => $videos->coverIsPublic($this->video->id));

    foreach ([...$find, ...$play, ...$cover] as $plan) {
        expect($plan)->not->toContain('Seq Scan')->toContain('Index');
    }
    expect([count($find), count($play), count($cover)])->toBe([1, 1, 1]);
});
