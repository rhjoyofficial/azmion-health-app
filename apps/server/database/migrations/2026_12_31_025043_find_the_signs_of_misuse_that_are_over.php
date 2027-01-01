<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* A sign of misuse goes two years after it was last seen or decided, whichever is later; one that is open goes never (main, 1 Jan 2027). */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("CREATE INDEX fraud_signals_over_index ON fraud_signals (greatest(last_at, reviewed_at)) WHERE status <> 'open'");
        // The night asked by the day of the first sign before; nothing else does.
        DB::unprepared('DROP INDEX fraud_signals_created_index');
    }

    public function down(): void
    {
        DB::unprepared('CREATE INDEX fraud_signals_created_index ON fraud_signals (created_at)');
        DB::unprepared('DROP INDEX fraud_signals_over_index');
    }
};
