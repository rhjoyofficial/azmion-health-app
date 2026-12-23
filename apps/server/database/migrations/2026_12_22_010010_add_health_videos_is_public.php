<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Which health videos anybody may see without signing in (plan-WP-10 decision 24, CR-19 and CR-31).
 *
 * - is_public: false until somebody says otherwise. No video becomes public by a default.
 * - health_videos_public_check: a public video is published now, and a doctor's one was reviewed. So taking a video off
 *   clears the flag in the same statement, and one that comes back starts private.
 * - health_videos_public_index: the public list of one language, newest first, a page at a time.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_videos
                ADD COLUMN is_public boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT health_videos_public_check CHECK (
                    NOT is_public OR (status = 'published' AND (publisher_type = 'company' OR reviewed_at IS NOT NULL))
                );

            CREATE INDEX health_videos_public_index ON health_videos (language, published_at DESC, id DESC) WHERE is_public;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS health_videos_public_index;
            ALTER TABLE health_videos DROP CONSTRAINT IF EXISTS health_videos_public_check;
            ALTER TABLE health_videos DROP COLUMN IF EXISTS is_public;
            SQL);
    }
};
