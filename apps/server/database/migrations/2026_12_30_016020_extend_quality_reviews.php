<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Judging one call in twenty (plan-WP-16 decision 38). A review that is only handed out has no points yet, so they may be empty until
 * it is done; the list of questions is kept with it as it was; nobody judges their own consult; a judged one stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        $old = array_column(DB::select('SELECT id FROM quality_reviews ORDER BY id'), 'id');
        if ($old !== []) {
            throw new RuntimeException('2026_12_30_016020 stops: '.count($old).' review(s) without the list of their questions: '.implode(', ', $old).'. On a local database run migrate:fresh.');
        }
        DB::unprepared(<<<'SQL'
            ALTER TABLE quality_reviews
                ADD COLUMN criteria jsonb NOT NULL,
                ADD COLUMN assigned_at timestamptz(6) NOT NULL DEFAULT now(),
                ALTER COLUMN reviewer_id DROP NOT NULL,
                ALTER COLUMN scores DROP NOT NULL,
                ALTER COLUMN total_score DROP NOT NULL,
                DROP CONSTRAINT quality_reviews_done_check,
                ADD CONSTRAINT quality_reviews_criteria_check CHECK (jsonb_typeof(criteria) = 'array' AND jsonb_array_length(criteria) > 0),
                -- Without a reviewer it waits: no medical lead may judge it now.
                ADD CONSTRAINT quality_reviews_reviewer_check CHECK (reviewer_id IS NOT NULL OR status = 'assigned'),
                -- Counted, so a NULL never slips through: points, answers and a time, or none of them.
                ADD CONSTRAINT quality_reviews_done_check CHECK (num_nonnulls(scores, total_score, done_at) = CASE status WHEN 'done' THEN 3 ELSE 0 END);

            CREATE OR REPLACE FUNCTION quality_reviews_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    -- Only the free words may go, at a deletion of the patient (CallSection).
                    IF OLD.status = 'done' AND NEW IS DISTINCT FROM OLD AND (NEW.comments_enc IS NOT NULL
                        OR to_jsonb(NEW) - ARRAY['comments_enc', 'updated_at'] <> to_jsonb(OLD) - ARRAY['comments_enc', 'updated_at']) THEN
                        RAISE EXCEPTION 'review %: what was judged stays as it was judged', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (NEW.consult_id, NEW.criteria) IS DISTINCT FROM (OLD.consult_id, OLD.criteria) THEN
                        RAISE EXCEPTION 'review %: its consult and its questions never change', OLD.id USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                PERFORM 1 FROM consults c JOIN doctors d ON d.id = c.doctor_id WHERE c.id = NEW.consult_id AND d.user_id = NEW.reviewer_id;
                IF FOUND THEN
                    RAISE EXCEPTION 'review %: a doctor does not judge an own consult', NEW.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER quality_reviews_guard BEFORE INSERT OR UPDATE ON quality_reviews FOR EACH ROW EXECUTE FUNCTION quality_reviews_guard();

            -- Q: the consults that ended yesterday, for the sample.
            CREATE INDEX consults_ended_index ON consults (ended_at) WHERE ended_at IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX consults_ended_index;
            DROP TRIGGER quality_reviews_guard ON quality_reviews;
            DROP FUNCTION quality_reviews_guard();
            -- The old table cannot hold a review without points: one that was only handed out goes, a judged one stays.
            DELETE FROM quality_reviews WHERE status = 'assigned';
            ALTER TABLE quality_reviews
                DROP CONSTRAINT quality_reviews_done_check, DROP CONSTRAINT quality_reviews_reviewer_check,
                DROP COLUMN criteria, DROP COLUMN assigned_at,
                ALTER COLUMN reviewer_id SET NOT NULL,
                ALTER COLUMN scores SET NOT NULL,
                ALTER COLUMN total_score SET NOT NULL,
                ADD CONSTRAINT quality_reviews_done_check CHECK (status <> 'done' OR done_at IS NOT NULL);
            SQL);
    }
};
