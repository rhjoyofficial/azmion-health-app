<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The picture out of the film stays when an own cover takes its place, so that the uploader can go back to it (left over from the walk
 * of 23a, plan-WP-23 "Order of work"). It belongs to the film: it goes with it, and with the files of a video that is over.
 * A video made before this migration has none, and its page offers nothing.
 *
 * And one index: the nightly look for originals that have been kept long enough (decision 11).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_videos
                ADD COLUMN film_cover_file_id uuid NULL,
                ADD CONSTRAINT health_videos_film_cover_file_id_foreign FOREIGN KEY (film_cover_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                ADD CONSTRAINT health_videos_film_cover_check CHECK (film_cover_file_id IS NULL OR (source_file_id IS NOT NULL AND files_removed_at IS NULL));
            CREATE INDEX health_videos_film_cover_file_id_index ON health_videos (film_cover_file_id);
            CREATE INDEX health_videos_source_due_index ON health_videos (published_at) WHERE status = 'published' AND source_removed_at IS NULL;
            SQL);
    }

    /** The files themselves stay in the store; FilmLeftovers and the sweep find what no row names. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX health_videos_source_due_index;
            ALTER TABLE health_videos DROP COLUMN film_cover_file_id;
            SQL);
    }
};
