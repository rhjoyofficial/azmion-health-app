<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The numbers of the health videos (plan-WP-23 "Database first", 023110; decisions 21 and 22).
 *
 * - The views of one video are the sum of its days in daily_metrics; the index gives those rows without reading other numbers.
 * - We count views and not people: who watched which video says something about that person's health. No code writes user_id, and
 *   now the table refuses it as well, whoever builds the next app on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX daily_metrics_video_plays_index ON daily_metrics (dimension) WHERE metric = 'video_plays';
            ALTER TABLE health_video_events ADD CONSTRAINT health_video_events_no_person_check CHECK (user_id IS NULL);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_video_events DROP CONSTRAINT health_video_events_no_person_check;
            DROP INDEX daily_metrics_video_plays_index;
            SQL);
    }
};
