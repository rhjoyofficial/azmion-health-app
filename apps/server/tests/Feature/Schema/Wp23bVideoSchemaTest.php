<?php

declare(strict_types=1);

use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoEvent;
use App\Modules\Education\Models\HealthVideoReport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;
use Tests\Support\VideoFixtures;

/*
 * Watching a health video (plan-WP-23 "Database first"), migrations 2026_12_31_023100, 023110 and 023120: three more reasons for a
 * report, the index behind the views of a video, no person in a watch event, and the picture out of the film that stays when an own
 * cover takes its place. By raw SQL: no Action stands in between.
 */

const WP23B_MIGRATIONS = ['2026_12_31_023100_widen_video_reports', '2026_12_31_023110_add_video_numbers', '2026_12_31_023120_keep_video_film_cover'];

function wp23bMigration(int $number): object
{
    return require database_path('migrations/'.WP23B_MIGRATIONS[$number].'.php');
}

/** @return array<string, list<string>> what these three may leave behind or forget */
function wp23bWorld(): array
{
    $names = fn (string $sql): array => array_column(DB::select($sql), 'name');
    $tables = "('health_videos', 'health_video_reports', 'health_video_events', 'daily_metrics')";

    return [
        'columns' => $names("SELECT table_name || '.' || column_name || ' ' || is_nullable AS name FROM information_schema.columns WHERE table_schema = 'public' AND table_name IN {$tables} ORDER BY 1"),
        'constraints' => $names("SELECT conrelid::regclass || '.' || conname || ' ' || pg_get_constraintdef(oid) AS name FROM pg_constraint WHERE conrelid::regclass::text IN {$tables} ORDER BY 1"),
        'indexes' => $names("SELECT indexdef AS name FROM pg_indexes WHERE schemaname = 'public' AND tablename IN {$tables} ORDER BY 1"),
        'triggers' => $names("SELECT pg_get_triggerdef(oid) || ' ' || tgenabled::text AS name FROM pg_trigger WHERE tgrelid::regclass::text IN {$tables} AND NOT tgisinternal ORDER BY 1"),
    ];
}

describe('the reasons of a report', function (): void {
    it('takes the eight reasons of the plan', function (string $reason): void {
        schemaAccepts(fn () => HealthVideoReport::factory()->create(['reason' => $reason]));
    })->with(['person_shown', 'unsafe_advice', 'wrong_information', 'advertising', 'copyright', 'offensive', 'not_health', 'other']);
});

describe('who watched', function (): void {
    it('takes no person in a watch event, from nobody', function (string $event): void {
        $values = ['occurred_at' => now(), 'video_id' => (string) Str::uuid(), 'event' => $event, 'low_data' => false, 'surface' => 'patient_web'];

        schemaRefuses(fn () => DB::table('health_video_events')->insert([...$values, 'user_id' => (string) Str::uuid7()]), 'health_video_events_no_person_check');
        schemaAccepts(fn () => DB::table('health_video_events')->insert([...$values, 'user_id' => null]));
    })->with(['play', 'complete']);
});

describe('the picture out of the film', function (): void {
    it('belongs to a film', function (): void {
        $video = HealthVideo::factory()->create(['source_file_id' => null, 'duration_seconds' => null]);

        schemaRefuses(fn () => DB::table('health_videos')->where('id', $video->id)->update(['film_cover_file_id' => VideoFixtures::file('image/jpeg')]), 'health_videos_film_cover_check');
    });

    it('goes with "another film", and with the files of a video that is over', function (): void {
        $picture = VideoFixtures::file('image/jpeg');
        $video = HealthVideo::factory()->at('unpublished')->create(['film_cover_file_id' => $picture]);
        $draft = ['status' => 'draft', 'source_file_id' => null, 'duration_seconds' => null, 'cover_file_id' => null, 'caption_file_id' => null, 'reviewed_at' => null, 'reviewed_by' => null];
        $write = fn (array $values) => fn () => DB::table('health_videos')->where('id', $video->id)->update($values);

        schemaRefuses($write($draft), 'health_videos_film_cover_check');
        schemaRefuses($write(['files_removed_at' => now()]), 'health_videos_film_cover_check');
        schemaAccepts($write(['files_removed_at' => now(), 'film_cover_file_id' => null]));
    });

    it('holds its file', function (): void {
        $picture = VideoFixtures::file('image/jpeg');
        HealthVideo::factory()->create(['film_cover_file_id' => $picture]);

        schemaRefuses(fn () => DB::table('files')->where('id', $picture)->delete(), 'health_videos_film_cover_file_id_foreign');
    });
});

it('serves each new query with its own index', function (string $sql, array $bindings, string $index): void {
    expect(IndexPlan::of($sql, $bindings))->toContain($index);
})->with([
    'the views of the videos of one page' => ["SELECT dimension, sum(value) FROM daily_metrics WHERE metric = 'video_plays' AND dimension = ? GROUP BY dimension", ['a video'], 'daily_metrics_video_plays_index'],
    'originals that were kept long enough' => [
        "SELECT id FROM health_videos WHERE status = 'published' AND source_removed_at IS NULL AND published_at < now() - interval '90 days' ORDER BY published_at LIMIT 200", [], 'health_videos_source_due_index',
    ],
    'reports of the old days' => [
        "SELECT id FROM health_video_reports WHERE status IN ('dismissed','actioned') AND created_at < now() - interval '2 years' AND handled_at < now() - interval '2 years' LIMIT 200", [], 'health_video_reports_status_created_index',
    ],
]);

it('goes back step by step to what stood before, and forward again to the same', function (): void {
    $with = wp23bWorld();
    foreach ([2, 1, 0] as $number) {
        wp23bMigration($number)->down();
    }
    $before = wp23bWorld();
    foreach ([0, 1, 2] as $number) {
        wp23bMigration($number)->up();
    }

    // The new column stands last in the table, so only the order of the lists is compared here, and they are sorted.
    expect(wp23bWorld())->toBe($with)
        ->and(implode("\n", $before['columns']))->not->toContain('film_cover_file_id')
        ->and(implode("\n", $before['constraints']))->not->toContain('person_shown\'::text, \'unsafe')->not->toContain('no_person_check')
        ->and(implode("\n", $before['indexes']))->not->toContain('video_plays')->not->toContain('source_due');
});

it('keeps every report on the way back: a reason the old table does not know stands in the note', function (): void {
    $old = HealthVideoReport::factory()->create(['reason' => 'offensive', 'note' => 'As it was']);
    $without = HealthVideoReport::factory()->create(['reason' => 'copyright', 'note' => null]);
    $long = HealthVideoReport::factory()->create(['reason' => 'person_shown', 'note' => str_repeat('ক', 500)]);
    HealthVideoEvent::factory()->create();
    foreach ([2, 1, 0] as $number) {
        wp23bMigration($number)->down();
    }
    $row = fn (HealthVideoReport $report): object => DB::table('health_video_reports')->where('id', $report->id)->first(['reason', 'note', 'status']);

    expect($row($old))->toEqual((object) ['reason' => 'offensive', 'note' => 'As it was', 'status' => 'open'])
        ->and($row($without))->toEqual((object) ['reason' => 'other', 'note' => '[copyright] ', 'status' => 'open'])
        ->and($row($long)->reason)->toBe('other')
        ->and($row($long)->note)->toStartWith('[person_shown] ক')
        ->and(mb_strlen((string) $row($long)->note))->toBe(500);
    // The guard is awake again.
    schemaRefuses(fn () => DB::table('health_video_reports')->where('id', $old->id)->update(['reason' => 'other']), 'reason and note never change');
});
