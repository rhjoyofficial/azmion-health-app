<?php

declare(strict_types=1);

use App\Modules\Admin\Actions\CmsImageCopies;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Support\VideoCovers;
use App\Modules\Education\Support\VideoSide;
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
    // Taken before ANALYZE and EXPLAIN, which the listener hears too.
    $reads = $sent;
    foreach (['health_videos', 'health_video_renditions', 'health_video_topics', 'files'] as $table) {
        DB::statement("ANALYZE {$table}");
    }
    DB::statement('SET LOCAL enable_seqscan = off');
    DB::statement('SET LOCAL enable_sort = off');

    return array_map(
        fn (array $query): string => implode("\n", array_column(DB::select('EXPLAIN '.$query[0], $query[1]), 'QUERY PLAN')),
        $reads,
    );
}

/** 500 more public videos like this one, so that walking through all of them costs more than going straight to one. */
function videoPlanCrowd(HealthVideo $like): void
{
    DB::statement(<<<'SQL'
        INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption)
        SELECT uuidv4(), 'health-videos', 'sample/crowd-' || n || '-' || k || '.mp4', 'video/mp4', 4096, sha256(convert_to('crowd-' || n || k, 'UTF8')), 'bucket'
          FROM generate_series(1, 500) n CROSS JOIN (VALUES ('standard'), ('low_data')) kinds (k)
        SQL);
    // Everybody has a film of their own: a video that becomes published touches the others with the same film (023000), and one
    // statement for them all could not do that.
    DB::statement(<<<'SQL'
        INSERT INTO health_videos (publisher_type, uploaded_by, topic_id, language, title, source_file_id, duration_seconds, status, is_sample, has_speech)
        SELECT 'company', v.uploaded_by, v.topic_id, v.language, 'Sample: crowd ' || n, f.id, 180, 'draft', true, false
          FROM health_videos v CROSS JOIN generate_series(1, 500) n JOIN files f ON f.object_key = 'sample/crowd-' || n || '-standard.mp4' WHERE v.id = ?
        SQL, [$like->id]);
    DB::statement(<<<'SQL'
        INSERT INTO health_video_renditions (video_id, kind, file_id, height, bitrate_kbps, status)
        SELECT v.id, k, f.id, 360, 800, 'ready'
          FROM health_videos v CROSS JOIN (VALUES ('standard'), ('low_data')) kinds (k)
          JOIN files f ON f.object_key = 'sample/crowd-' || split_part(v.title, ' ', 3) || '-' || k || '.mp4'
         WHERE v.title LIKE 'Sample: crowd %'
        SQL);
    $crowd = DB::table('health_videos')->where('title', 'like', 'Sample: crowd %');
    (clone $crowd)->update(['status' => 'processing']);
    (clone $crowd)->update(['status' => 'published', 'published_at' => '2026-12-31 05:00:00+00']);
    (clone $crowd)->update(['is_public' => true]);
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
    videoPlanCrowd($this->video);
    $file = Videos::fileIdOf($this->video);

    $find = videoPlans(fn (ReadPublicVideos $videos) => $videos->find($this->video->id, 'bn'));
    $play = videoPlans(fn (ReadPublicVideos $videos) => $videos->playable($file));
    $cover = videoPlans(fn (ReadPublicVideos $videos) => $videos->coverIsPublic($this->video->id));

    expect([count($find), count($play), count($cover)])->toBe([1, 1, 1])
        ->and($find[0])->toContain('health_videos_pkey')
        ->and($play[0])->toContain('health_video_renditions_file_id_index')->toContain('health_videos_pkey')
        ->and($cover[0])->toContain('health_videos_pkey');
    // None of them walks through the public videos to find its one.
    foreach ([...$find, ...$play, ...$cover] as $plan) {
        expect($plan)->not->toContain('Seq Scan')->not->toContain('health_videos_public_index');
    }
});

it('finds the small copies of a picture by the start of their keys, not by reading every public file', function (Closure $read): void {
    $covered = [$this->video];
    for ($number = 1; $number <= 11; $number++) {
        $covered[] = Videos::public(['published_at' => '2027-01-'.(10 + $number).' 05:00:00+00']);
    }
    foreach ($covered as $video) {
        Videos::cover($video);
    }
    $others = fn (int $times): bool => DB::statement(<<<'SQL'
        INSERT INTO files (id, bucket, object_key, mime, size_bytes, sha256, encryption)
        SELECT uuidv4(), 'public-media', folder || '/' || uuidv4() || '/w' || width, 'image/webp', 4096, sha256('x'), 'none'
          FROM generate_series(1, ?::int) n CROSS JOIN (VALUES ('cms-variants'), ('video-cover-variants')) folders (folder) CROSS JOIN (VALUES (480), (960)) widths (width)
        SQL, [$times]);
    // What earlier tests rolled back lies in the table and its index until it is cleaned up, and makes the index dearer. It is made here,
    // so that the plan does not depend on which tests ran before.
    DB::beginTransaction();
    $others(1000);
    DB::rollBack();
    $others(500);
    $sent = [];
    DB::listen(function ($query) use (&$sent): void {
        if (str_contains($query->sql, '-variants/')) {
            $sent[] = [$query->sql, $query->bindings];
        }
    });
    $read($this->video->id, $covered);
    $reads = $sent;
    DB::statement('ANALYZE files');

    expect($reads)->toHaveCount(1);
    $plan = implode("\n", array_column(DB::select('EXPLAIN '.$reads[0][0], $reads[0][1]), 'QUERY PLAN'));
    expect($plan)->toContain('files_live_key_index')->not->toContain('Seq Scan on files');
})->with([
    'the covers of a list' => [fn (string $id) => app(ReadPublicVideos::class)->list('bn', null, null, null, 12)],
    'the cover of one video' => [fn (string $id) => app(ReadPublicVideos::class)->find($id, 'bn')],
    'the pictures of a page' => [fn (string $id) => app(CmsImageCopies::class)->pictures([$id])],
    'the twelve pictures of a page' => [fn (string $id, array $videos) => app(CmsImageCopies::class)->pictures(array_column($videos, 'id'))],
    'the covers of the list of the office' => [fn (string $id, array $videos) => VideoCovers::addresses(VideoSide::Company, array_map(fn (HealthVideo $video): HealthVideo => $video->refresh(), $videos))],
]);
