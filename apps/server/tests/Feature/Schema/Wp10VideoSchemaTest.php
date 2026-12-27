<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideo;
use Illuminate\Support\Facades\DB;
use Tests\Support\SiteFixturesVideos as Videos;

/*
 * health_videos.is_public (plan-WP-10 "Database first", CR-19, CR-31), migration 2026_12_22_010010: a video is private
 * until somebody says otherwise, and the database itself refuses a public video that is not published now, or a doctor's
 * video nobody reviewed.
 */

const WP10_VIDEO_MIGRATION = '2026_12_22_010010_add_health_videos_is_public';

function wp10VideoFlag(HealthVideo $video, bool $public): void
{
    DB::table('health_videos')->where('id', $video->id)->update(['is_public' => $public]);
}

/** @return array{columns: list<string>, constraints: list<string>, indexes: list<string>, triggers: list<string>} */
function wp10VideoTable(): array
{
    $names = fn (string $sql): array => array_column(DB::select($sql), 'name');

    return [
        'columns' => $names("SELECT column_name AS name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'health_videos' ORDER BY 1"),
        'constraints' => $names("SELECT conname AS name FROM pg_constraint WHERE conrelid = 'health_videos'::regclass ORDER BY 1"),
        'indexes' => $names("SELECT indexname AS name FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'health_videos' ORDER BY 1"),
        'triggers' => $names("SELECT tgname AS name FROM pg_trigger WHERE tgrelid = 'health_videos'::regclass AND NOT tgisinternal ORDER BY 1"),
    ];
}

it('makes every video private until somebody says otherwise', function (): void {
    $video = Videos::published();

    expect($video->is_public)->toBeFalse();
    schemaRefuses(fn () => DB::table('health_videos')->where('id', $video->id)->update(['is_public' => null]), 'null value in column "is_public"');
});

it('lets a published company video be public, and private again', function (): void {
    $video = Videos::published();

    schemaAccepts(fn () => wp10VideoFlag($video, true));
    expect($video->refresh()->is_public)->toBeTrue();
    schemaAccepts(fn () => wp10VideoFlag($video, false));
    expect($video->refresh()->is_public)->toBeFalse();
});

it('refuses a public company video in any status but published', function (string $status): void {
    $video = HealthVideo::factory()->company()->at($status)->create();

    schemaRefuses(fn () => wp10VideoFlag($video, true), 'health_videos_public_check');
})->with(['draft', 'processing', 'failed', 'unpublished']);

it('refuses a public doctor video in any status but published', function (string $status): void {
    $video = HealthVideo::factory()->at($status)->create();

    schemaRefuses(fn () => wp10VideoFlag($video, true), 'health_videos_public_check');
})->with(['draft', 'processing', 'in_review', 'rejected', 'failed', 'unpublished']);

it('refuses a public doctor video nobody reviewed, also a published one', function (): void {
    $video = HealthVideo::factory()->at('published')->create();
    expect($video->refresh()->reviewed_at)->toBeNull();

    schemaRefuses(fn () => wp10VideoFlag($video, true), 'health_videos_public_check');
});

it('lets a reviewed and published doctor video be public', function (): void {
    $video = HealthVideo::factory()->create(['has_speech' => false, 'public_allowed' => true]);
    $video->update(['status' => 'processing']);
    foreach (['standard', 'low_data'] as $kind) {
        Videos::rendition($video, $kind, Videos::file());
    }
    $video->update(['status' => 'ready']);
    $video->update(['status' => 'in_review', 'submitted_at' => '2027-01-10 05:00:00+00']);
    $reviewer = Videos::draft()->uploaded_by;
    $video->update(['status' => 'published', 'published_at' => '2027-01-10 07:00:00+00', 'reviewed_by' => $reviewer, 'reviewed_at' => '2027-01-10 07:00:00+00']);

    schemaAccepts(fn () => wp10VideoFlag($video, true));
});

it('takes a public video off only with the flag cleared in the same statement', function (): void {
    $video = Videos::public();
    $off = ['status' => 'unpublished', 'unpublished_at' => '2027-01-14 05:00:00+00', 'unpublished_by' => $video->uploaded_by, 'unpublish_reason' => 'Test'];

    schemaRefuses(fn () => DB::table('health_videos')->where('id', $video->id)->update($off), 'health_videos_public_check');
    schemaAccepts(fn () => DB::table('health_videos')->where('id', $video->id)->update([...$off, 'is_public' => false]));

    // A company video may come back; it starts private again.
    DB::table('health_videos')->where('id', $video->id)->update(['status' => 'published']);
    expect($video->refresh()->is_public)->toBeFalse();
});

it('has an index of the public videos only, in the order of the list', function (): void {
    $index = (string) DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'health_videos_public_index'");

    expect($index)->toEndWith('USING btree (language, published_at DESC, id DESC) WHERE is_public');
});

it('goes back to the table as it was: the index, the rule and the column, nothing else', function (): void {
    $migration = require database_path('migrations/'.WP10_VIDEO_MIGRATION.'.php');
    // The migrations that came later and use the column go back first, as migrate:rollback does it (plan-WP-23).
    $later = array_map(fn (string $path): object => require $path, glob(database_path('migrations/2026_12_25_0230*.php')) ?: []);
    foreach (array_reverse($later) as $one) {
        $one->down();
    }
    $with = wp10VideoTable();

    $migration->down();
    $without = wp10VideoTable();

    expect(array_values(array_diff($with['columns'], $without['columns'])))->toBe(['is_public'])
        ->and(array_values(array_diff($with['indexes'], $without['indexes'])))->toBe(['health_videos_public_index'])
        ->and(array_values(array_filter(array_diff($with['constraints'], $without['constraints']), fn (string $name): bool => ! str_contains($name, 'not_null'))))
        ->toBe(['health_videos_public_check'])
        ->and($without['triggers'])->toBe($with['triggers'])
        ->and(array_diff($without['columns'], $with['columns']))->toBe([]);

    $migration->up();
    expect(wp10VideoTable())->toBe($with);
});
