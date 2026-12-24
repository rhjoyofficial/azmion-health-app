<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M03, for WP-12 (plan-WP-12 decision 31, query Q5): the times patients hold that no longer fit the doctor's plan. The job
 * that asks whether the doctor can still come reads them every five minutes; there are few of them among many slots.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX slots_unkept_index ON slots (starts_at) WHERE status IN ('held','booked') AND release_to <> 'open'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX slots_unkept_index');
    }
};
