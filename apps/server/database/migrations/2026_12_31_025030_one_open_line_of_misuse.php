<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The list of misuse (plan-WP-25 decisions 21 to 23): one open line for one subject, seen again and again (`times`, `last_at`), with what
 * was counted (`amount`: households, refunds, codes). A decision has a note, and is quiet until `quiet_until`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE fraud_signals
                ADD COLUMN amount integer NOT NULL DEFAULT 1,
                ADD COLUMN times integer NOT NULL DEFAULT 1,
                ADD COLUMN last_at timestamptz(6) NOT NULL DEFAULT now(),
                ADD COLUMN decided_note text NULL,
                ADD COLUMN quiet_until timestamptz(6) NULL;
            UPDATE fraud_signals SET last_at = created_at;
            UPDATE fraud_signals SET reviewed_at = COALESCE(reviewed_at, updated_at), decided_note = 'Decided before there was a page', quiet_until = updated_at WHERE status <> 'open';
            -- The rules wrote a new line each time until now: the newest one stays and counts the others.
            WITH open AS (
                SELECT id, row_number() OVER same AS place, count(*) OVER (PARTITION BY signal, subject_type, subject_id) AS times
                  FROM fraud_signals WHERE status = 'open' WINDOW same AS (PARTITION BY signal, subject_type, subject_id ORDER BY created_at DESC, id DESC)
            ), gone AS (
                DELETE FROM fraud_signals f USING open o WHERE f.id = o.id AND o.place > 1
            )
            UPDATE fraud_signals f SET times = o.times FROM open o WHERE f.id = o.id AND o.place = 1 AND o.times > 1;

            ALTER TABLE fraud_signals
                ADD CONSTRAINT fraud_signals_amount_check CHECK (amount > 0 AND times > 0),
                ADD CONSTRAINT fraud_signals_decided_check CHECK (num_nulls(reviewed_at, decided_note, quiet_until) = CASE status WHEN 'open' THEN 3 ELSE 0 END),
                ADD CONSTRAINT fraud_signals_note_check CHECK (decided_note IS NULL OR char_length(decided_note) BETWEEN 10 AND 500);
            CREATE UNIQUE INDEX fraud_signals_one_open_unique ON fraud_signals (signal, subject_type, subject_id) WHERE status = 'open';
            -- Q: was this subject decided before, and is it still quiet.
            CREATE INDEX fraud_signals_subject_index ON fraud_signals (signal, subject_type, subject_id, created_at DESC, id DESC);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX fraud_signals_subject_index, fraud_signals_one_open_unique;
            ALTER TABLE fraud_signals
                DROP CONSTRAINT fraud_signals_amount_check, DROP CONSTRAINT fraud_signals_decided_check, DROP CONSTRAINT fraud_signals_note_check,
                DROP COLUMN amount, DROP COLUMN times, DROP COLUMN last_at, DROP COLUMN decided_note, DROP COLUMN quiet_until;
            SQL);
    }
};
