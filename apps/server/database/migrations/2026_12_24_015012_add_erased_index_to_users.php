<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M09, for WP-15 (plan-WP-15 decision 9): which logins are erased? The nightly look for rows that were written while a login was erased
 * begins with them (LateRows). They are few among all logins, and no other read asks for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX users_erased_index ON users (id) WHERE status = 'erased'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX users_erased_index');
    }
};
