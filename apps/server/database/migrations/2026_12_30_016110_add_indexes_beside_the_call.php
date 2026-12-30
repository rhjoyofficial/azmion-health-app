<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The list of the office shows the calls of a day (plan-WP-16, routes). "A doctor now" has no slot, so it stands where its doctor came,
 * and before that where the patient came into the line (CallHeads). Without this index every look at a day would read the whole line of
 * all years.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE INDEX queue_entries_moment_index ON queue_entries ((coalesce(assigned_at, entered_at)))');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX queue_entries_moment_index');
    }
};
