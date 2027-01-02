<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The count behind IN-2027-000123 (plan-WP-19 decision 26, the number of plan-WP-24). The guard and the links of an incident come with WP-24. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE SEQUENCE incident_number_seq AS bigint MINVALUE 1 START 1 NO CYCLE;
            ALTER SEQUENCE incident_number_seq OWNED BY incidents.number;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP SEQUENCE incident_number_seq;');
    }
};
