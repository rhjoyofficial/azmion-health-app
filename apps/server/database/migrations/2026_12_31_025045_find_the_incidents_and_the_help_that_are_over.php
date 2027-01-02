<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* The night finds the incidents and the sessions of health workers by the day they were closed. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('CREATE INDEX incidents_closed_index ON incidents (closed_at)');
        DB::unprepared('CREATE INDEX assist_sessions_closed_index ON assist_sessions (closed_at)');
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX assist_sessions_closed_index');
        DB::unprepared('DROP INDEX incidents_closed_index');
    }
};
