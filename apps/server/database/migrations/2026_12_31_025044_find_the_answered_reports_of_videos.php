<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* An answered report of a video goes years after its answer; the night finds it by that day. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX health_video_reports_handled_index ON health_video_reports (handled_at) WHERE handled_at IS NOT NULL');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX health_video_reports_handled_index');
    }
};
