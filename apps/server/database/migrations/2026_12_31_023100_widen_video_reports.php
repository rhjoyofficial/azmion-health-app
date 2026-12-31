<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Reports about health videos (plan-WP-23 "Database first", 023100; decision 23). Three more reasons: somebody is shown who did not
 * agree, copyright, and advertising. The indexes stay.
 *
 * The way back keeps every report: a reason the old table does not know becomes "other", and the word goes in front of the note. No
 * reason ever changes otherwise (health_video_reports_guard), so the guard sleeps for that one statement.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_video_reports
                DROP CONSTRAINT health_video_reports_reason_check,
                ADD CONSTRAINT health_video_reports_reason_check CHECK (reason IN
                    ('person_shown','unsafe_advice','wrong_information','advertising','copyright','offensive','not_health','other'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_video_reports DISABLE TRIGGER health_video_reports_guard;
            UPDATE health_video_reports SET reason = 'other', note = left('[' || reason || '] ' || coalesce(note, ''), 500)
                WHERE reason IN ('person_shown','copyright','advertising');
            ALTER TABLE health_video_reports ENABLE TRIGGER health_video_reports_guard;
            ALTER TABLE health_video_reports
                DROP CONSTRAINT health_video_reports_reason_check,
                ADD CONSTRAINT health_video_reports_reason_check CHECK (reason IN
                    ('wrong_information','unsafe_advice','offensive','not_health','other'));
            SQL);
    }
};
