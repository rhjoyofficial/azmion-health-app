<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Once per event, and so many parts a day (plan-WP-15 "Database first", 015005; decisions 3 and 6).
 *
 * - notice_keys: one row per thing that may happen once ("booking confirmed, this start, this login, in the app"). Written in
 *   the transaction of the notice, so two that are told the same event make one notice. A key says no name and no health.
 * - sms_day_pots: the SMS parts of one Dhaka day per pot. One UPDATE with the ceiling in its WHERE takes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE notice_keys (
                key text NOT NULL PRIMARY KEY,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                keep_until timestamptz(6) NOT NULL,
                CONSTRAINT notice_keys_key_check CHECK (key ~ '^[a-z][a-z0-9_.]{2,60}:[0-9a-f]{64}$'),
                CONSTRAINT notice_keys_keep_check CHECK (keep_until > created_at)
            );
            -- Q: which keys are over (every night).
            CREATE INDEX notice_keys_keep_until_index ON notice_keys (keep_until);

            CREATE TABLE sms_day_pots (
                day date NOT NULL,
                pot text NOT NULL,
                parts integer NOT NULL DEFAULT 0,
                messages integer NOT NULL DEFAULT 0,
                refused integer NOT NULL DEFAULT 0,
                told_at timestamptz(6) NULL,
                PRIMARY KEY (day, pot),
                CONSTRAINT sms_day_pots_pot_check CHECK (pot IN
                    ('code_staff','code_known','code_new','critical','urgent','night_alarm','normal')),
                CONSTRAINT sms_day_pots_counts_check CHECK (messages >= 0 AND messages <= parts AND refused >= 0)
            );
            SQL);
    }

    /** No words and no money in them. */
    public function down(): void
    {
        DB::unprepared('DROP TABLE sms_day_pots; DROP TABLE notice_keys;');
    }
};
