<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Emergency access, used for the first time (plan-WP-19 decisions 22 and 23). That a row stays as it was written, and the review with it,
 * is a rule of the table since WP-03 (emergency_accesses_review_only). New here:
 *
 * - emergency_accesses_not_opener_check: nobody reviews what they opened. Another login of the same human is asked by the Action.
 * - review_note_enc: what the reviewer wrote. Written once, with the review.
 * - emergency_accesses_window_index in place of the one on user_id: "has this login an open window on this person?", asked for every item.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            ALTER TABLE emergency_accesses
                ADD COLUMN review_note_enc text NULL,
                ADD CONSTRAINT emergency_accesses_not_opener_check CHECK (reviewed_by <> user_id),
                ADD CONSTRAINT emergency_accesses_review_note_check CHECK (review_note_enc IS NULL OR reviewed_at IS NOT NULL);
            -- Q: the open window of a login on a person.
            CREATE INDEX emergency_accesses_window_index ON emergency_accesses (user_id, person_id, expires_at DESC);
            DROP INDEX emergency_accesses_user_id_index;
            -- Q: windows that ended and whose patient was not told.
            CREATE INDEX emergency_accesses_tell_patient_index ON emergency_accesses (expires_at) WHERE patient_notified_at IS NULL;
            SQL);
        $this->reviewColumns("'reviewed_by','reviewed_at','review_outcome','review_note_enc','patient_notified_at'");
    }

    /** Refuses while a review has a note: it would be lost. */
    public function down(): void
    {
        $ids = array_column(DB::select('SELECT id FROM emergency_accesses WHERE review_note_enc IS NOT NULL ORDER BY id'), 'id');
        if ($ids !== []) {
            throw new RuntimeException(sprintf('2026_12_31_019035 stops: reviews with a note. %d row(s): %s.', count($ids), implode(', ', $ids)));
        }
        $this->reviewColumns("'reviewed_by','reviewed_at','review_outcome','patient_notified_at'");
        DB::unprepared(<<<'SQL'
            SET LOCAL lock_timeout = '5s';
            DROP INDEX emergency_accesses_window_index, emergency_accesses_tell_patient_index;
            CREATE INDEX emergency_accesses_user_id_index ON emergency_accesses (user_id);
            ALTER TABLE emergency_accesses
                DROP CONSTRAINT emergency_accesses_not_opener_check,
                DROP CONSTRAINT emergency_accesses_review_note_check,
                DROP COLUMN review_note_enc;
            SQL);
    }

    /**
     * The guard of 2026_12_12_000250 with this list of columns that a review fills, each once.
     *
     * @param  literal-string  $columns
     */
    private function reviewColumns(string $columns): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION emergency_accesses_review_only() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                review_columns text[] := ARRAY[{$columns}];
                old_row jsonb := to_jsonb(OLD);
                new_row jsonb := to_jsonb(NEW);
                col text;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'append-only table emergency_accesses: DELETE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                -- Compared as jsonb minus the review columns, so a column added later is frozen too.
                IF (new_row - review_columns) IS DISTINCT FROM (old_row - review_columns) THEN
                    RAISE EXCEPTION 'append-only table emergency_accesses: only the review columns and patient_notified_at may change'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                FOREACH col IN ARRAY review_columns LOOP
                    IF old_row->col <> 'null'::jsonb AND (new_row->col) IS DISTINCT FROM (old_row->col) THEN
                        RAISE EXCEPTION 'emergency_accesses.% is set once and cannot change', col
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END LOOP;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
