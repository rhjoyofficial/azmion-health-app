<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WP-20b, group G (plan-WP-20 decisions 21 and 23): two indexes and a guard, no data. The month of the medical lead
 * reads the counts by their time; the nightly end reads old tasks by theirs. ai_jobs is only ever written in the order of time, so a
 * BRIN is enough there. The guard: a decision of the doctor carries the version of its line, so every write has to move it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q: the counts of a month.
            CREATE INDEX ai_draft_diffs_computed_at_index ON ai_draft_diffs (computed_at);
            -- Q: tasks whose days are over.
            CREATE INDEX ai_jobs_created_brin ON ai_jobs USING brin (created_at) WITH (pages_per_range = 32);
            SQL);
        RowVersion::guard('ai_draft_items');
    }

    public function down(): void
    {
        RowVersion::unguard('ai_draft_items');
        DB::unprepared(<<<'SQL'
            DROP INDEX ai_jobs_created_brin;
            DROP INDEX ai_draft_diffs_computed_at_index;
            SQL);
    }
};
