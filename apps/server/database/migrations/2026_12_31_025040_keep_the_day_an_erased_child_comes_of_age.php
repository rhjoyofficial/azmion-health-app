<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-25 decision 7: the years of a child's health record begin at the 18th birthday. An erasure empties the birth date, so it
 * leaves this one day, and only for somebody who was a child then.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE persons ADD COLUMN of_age_on date, ADD CONSTRAINT persons_of_age_check CHECK (of_age_on IS NULL OR erased_at IS NOT NULL)');
    }

    /** The day is lost with it, and nobody could tell it again: stops while one stands there. */
    public function down(): void
    {
        if (DB::table('persons')->whereNotNull('of_age_on')->exists()) {
            throw new RuntimeException('025040: the day an erased child comes of age stands nowhere else, so this migration cannot go back while there is one.');
        }
        DB::unprepared('ALTER TABLE persons DROP COLUMN of_age_on');
    }
};
