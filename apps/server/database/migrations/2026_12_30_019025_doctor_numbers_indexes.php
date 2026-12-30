<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/* Q: what happened on one day, for the numbers of the doctors (plan-WP-19 decision 25). `no_show_records` has its index already. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX consults_closed_ended_at_index ON consults (ended_at) WHERE status = 'closed';
            CREATE INDEX reviews_rated_index ON reviews (moderated_at) WHERE rating IS NOT NULL AND status = 'approved';
            CREATE INDEX doctor_earnings_earned_at_index ON doctor_earnings (earned_at);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX doctor_earnings_earned_at_index;
            DROP INDEX reviews_rated_index;
            DROP INDEX consults_closed_ended_at_index;
            SQL);
    }
};
