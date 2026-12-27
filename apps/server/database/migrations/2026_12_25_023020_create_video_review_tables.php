<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Who promised and who approved what (plan-WP-23 "Database first", 023020; decisions 14 to 18 and 26).
 *
 * - health_video_statements: the three promises of the person who uploaded, for one film and one wording.
 * - health_video_reviews: every round of the approval. The video keeps only its last answer; here each one stays, with the
 *   version of the page the reviewer saw, the film and what was ticked.
 * - Both are proof: never changed, never deleted, and the video they point at stays as well (RESTRICT). One door: a sample
 *   video, while sample:reset holds it open (dorodi.sample_reset, set by SampleRunner only).
 *   taken_off_at is the one thing that may be written later, once: staff took this film off. The video forgets that when it is
 *   approved with another film; the row of the film never does, so the same film is known when it is sent again.
 * - health_videos_answer_has_row: a video leaves `in_review` with an answer only when that answer stands in the reviews, with the
 *   same film, person and time. Without it "sent back" could be lost, and the short way to `published` would be open again.
 *   Asked at the end of the transaction, so the row and the move may come in either order.
 * - health_video_waits_for_person() reads the reviews now: a video that was sent back last, or that somebody else took off
 *   with no approval after it, needs a person. NOT EXISTS, because a video may never have had a review.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE health_video_statements (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NOT NULL,
                user_id uuid NOT NULL,
                source_file_id uuid NOT NULL,
                wording_version text NOT NULL,
                accepted_at timestamptz(6) NOT NULL,
                taken_off_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the video_id foreign key.
                CONSTRAINT health_video_statements_video_film_wording_unique UNIQUE (video_id, source_file_id, wording_version),
                CONSTRAINT health_video_statements_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_statements_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_statements_source_file_id_foreign FOREIGN KEY (source_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_statements_wording_version_check CHECK (wording_version ~ '^[0-9A-Za-z._-]{1,40}$')
            );
            CREATE INDEX health_video_statements_user_id_index ON health_video_statements (user_id);
            CREATE INDEX health_video_statements_source_file_id_index ON health_video_statements (source_file_id);

            CREATE TABLE health_video_reviews (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NOT NULL,
                row_version text NOT NULL,
                source_file_id uuid NOT NULL,
                reviewer_id uuid NOT NULL,
                decision text NOT NULL,
                checks jsonb NOT NULL,
                note text NULL,
                decided_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_video_reviews_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_reviews_source_file_id_foreign FOREIGN KEY (source_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_reviews_reviewer_id_foreign FOREIGN KEY (reviewer_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_reviews_row_version_check CHECK (row_version <> ''),
                CONSTRAINT health_video_reviews_decision_check CHECK (decision IN ('approved','sent_back')),
                -- Every tick is a plain true. Which ticks there are is asked by the Action: the list may grow.
                CONSTRAINT health_video_reviews_checks_check CHECK (
                    jsonb_typeof(checks) = 'object'
                    AND (decision <> 'approved'
                         OR (checks <> '{}'::jsonb AND NOT jsonb_path_exists(checks, '$.* ? (@.type() != "boolean" || @ == false)')))),
                CONSTRAINT health_video_reviews_note_check CHECK (decision <> 'sent_back' OR (note IS NOT NULL AND btrim(note) <> ''))
            );
            -- Q: the rounds of a video, newest first (also serves the video_id foreign key).
            CREATE INDEX health_video_reviews_video_decided_index ON health_video_reviews (video_id, decided_at DESC, id DESC);
            CREATE INDEX health_video_reviews_source_file_id_index ON health_video_reviews (source_file_id);
            CREATE INDEX health_video_reviews_reviewer_id_index ON health_video_reviews (reviewer_id);

            CREATE OR REPLACE FUNCTION health_video_papers_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM health_videos v WHERE v.id = OLD.video_id AND v.is_sample) THEN
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = 'health_video_statements' THEN
                    IF OLD.taken_off_at IS NULL AND NEW.taken_off_at IS NOT NULL
                       AND to_jsonb(NEW) - 'taken_off_at' = to_jsonb(OLD) - 'taken_off_at' THEN
                        RETURN NEW;
                    END IF;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER health_video_statements_append_only BEFORE UPDATE OR DELETE ON health_video_statements
                FOR EACH ROW EXECUTE FUNCTION health_video_papers_guard();
            CREATE TRIGGER health_video_statements_no_truncate BEFORE TRUNCATE ON health_video_statements
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER health_video_reviews_append_only BEFORE UPDATE OR DELETE ON health_video_reviews
                FOR EACH ROW EXECUTE FUNCTION health_video_papers_guard();
            CREATE TRIGGER health_video_reviews_no_truncate BEFORE TRUNCATE ON health_video_reviews
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE OR REPLACE FUNCTION health_video_answer_has_row() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- A video that is gone at the end has nothing to prove: sample:reset may answer and delete in one transaction.
                IF EXISTS (SELECT 1 FROM health_videos v WHERE v.id = NEW.id)
                   AND NOT EXISTS (SELECT 1 FROM health_video_reviews r
                                WHERE r.video_id = NEW.id AND r.source_file_id = NEW.source_file_id
                                  AND r.reviewer_id = NEW.reviewed_by AND r.decided_at = NEW.reviewed_at
                                  AND r.decision = CASE NEW.status WHEN 'published' THEN 'approved' ELSE 'sent_back' END) THEN
                    RAISE EXCEPTION 'health video %: its answer needs a row in health_video_reviews (same film, reviewer, time and decision)', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER health_videos_answer_has_row AFTER UPDATE ON health_videos
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (OLD.status = 'in_review' AND NEW.status IN ('published','rejected'))
                EXECUTE FUNCTION health_video_answer_has_row();

            CREATE OR REPLACE FUNCTION health_video_waits_for_person(video uuid, uploader uuid, taken_off_by uuid, taken_off_at timestamptz)
            RETURNS boolean
            LANGUAGE plpgsql AS $$
            BEGIN
                IF taken_off_at IS NOT NULL AND taken_off_by IS DISTINCT FROM uploader
                   AND NOT EXISTS (SELECT 1 FROM health_video_reviews r
                                    WHERE r.video_id = video AND r.decision = 'approved' AND r.decided_at > taken_off_at) THEN
                    RETURN true;
                END IF;
                RETURN coalesce((SELECT r.decision = 'sent_back' FROM health_video_reviews r
                                  WHERE r.video_id = video ORDER BY r.decided_at DESC, r.id DESC LIMIT 1), false);
            END;
            $$;

            -- Sent once is seen by the staff once: the promises of this very film say so.
            CREATE OR REPLACE FUNCTION health_video_film_was_sent(video uuid, film uuid) RETURNS boolean
            LANGUAGE plpgsql AS $$
            BEGIN
                RETURN EXISTS (SELECT 1 FROM health_video_statements s WHERE s.video_id = video AND s.source_file_id = film);
            END;
            $$;
            SQL);
    }

    /** The release script writes both tables to a file first (plan-WP-23 "Rollback"): they are proof. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER health_videos_answer_has_row ON health_videos;
            DROP FUNCTION health_video_answer_has_row();
            CREATE OR REPLACE FUNCTION health_video_waits_for_person(video uuid, uploader uuid, taken_off_by uuid, taken_off_at timestamptz)
            RETURNS boolean
            LANGUAGE plpgsql AS $$
            BEGIN
                RETURN taken_off_at IS NOT NULL AND taken_off_by IS DISTINCT FROM uploader;
            END;
            $$;
            CREATE OR REPLACE FUNCTION health_video_film_was_sent(video uuid, film uuid) RETURNS boolean
            LANGUAGE plpgsql AS $$
            BEGIN
                RETURN false;
            END;
            $$;
            DROP TABLE health_video_reviews, health_video_statements;
            DROP FUNCTION health_video_papers_guard();
            SQL);
    }
};
