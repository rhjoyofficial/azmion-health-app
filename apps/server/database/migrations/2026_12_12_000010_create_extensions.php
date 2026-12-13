<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * PostgreSQL extensions the schema needs (spec/02 header, plan-WP-03 decision 12):
 * citext (case-blind email), btree_gist (the EXCLUDE guard against overlapping slots), pg_trgm (name search).
 * Local and CI run as the database owner; the deploy WP grants them on the server.
 * down() leaves them in place: dropping an extension other objects may use is never worth the risk.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
    }

    public function down(): void
    {
        // Intentionally empty, see the header.
    }
};
