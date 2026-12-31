<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * Reviews (plan-WP-15 "Database first", 015030; decisions 35 to 40).
 *
 * - Only for a consult that is closed, that began and ended, and that the doctor did not close as "could not be completed". The database
 *   reads this from the consult itself, and takes the doctor from there. One per consult and side, as before.
 * - Nobody rates themselves, review_party(): not the doctor of the consult, also not with another login on the same number. Only this
 *   doctor writes the doctor's side.
 * - What was written stands sealed in `comment_enc`. `comment` holds public words only: they come together with the approval, and can only
 *   go away again. That they are the kept ones, letter for letter, is the work of PublishReview, because nobody reads a sealed text here.
 *   Words can go, they never change; stars, author and consult never change.
 * - A person of ours decides, an admin or operations, never the author and never the doctor. An approval without words says why.
 * - doctor_ratings: the public number of a doctor, written by CountReviewsJob alone, once a month. `counted_at` says which reviews
 *   are in it: a row whose state and mark do not agree has come or gone since then.
 * - A review leaves after its years through SupportRetentionDoor, or with its sample login (support_case_may_go, 015020).
 */
return new class extends Migration
{
    private const int AT_ONCE = 500;

    public function up(): void
    {
        $this->stopWhen(
            "SELECT string_agg(r.id::text, ', ') FROM reviews r JOIN consults c ON c.id = r.consult_id
              WHERE c.status <> 'closed' OR c.started_at IS NULL OR c.ended_at IS NULL OR c.close_kind = 'unable_to_complete' OR c.doctor_id IS NULL",
            'reviews of consults that were not held to their end',
        );
        $this->stopWhen("SELECT string_agg(id::text, ', ') FROM reviews WHERE author_side = 'patient' AND rating IS NULL", 'reviews of a patient without stars');

        DB::unprepared(<<<'SQL'
            ALTER TABLE reviews
                ADD COLUMN doctor_id uuid NULL REFERENCES doctors (id) ON DELETE RESTRICT,
                ADD COLUMN comment_enc text NULL,
                ADD COLUMN words_left_out text NULL,
                ADD COLUMN taken_down_at timestamptz(6) NULL,
                ADD COLUMN counted_at timestamptz(6) NULL,
                DROP CONSTRAINT reviews_status_check,
                DROP CONSTRAINT reviews_moderated_check;
            UPDATE reviews r SET doctor_id = c.doctor_id FROM consults c WHERE c.id = r.consult_id;
            SQL);
        $this->sealWords();

        DB::unprepared(<<<'SQL'
            ALTER TABLE reviews
                ALTER COLUMN doctor_id SET NOT NULL,
                ADD CONSTRAINT reviews_status_check CHECK (status IN ('pending','approved','rejected','withdrawn')),
                ADD CONSTRAINT reviews_moderated_check CHECK (status IN ('pending','withdrawn') OR moderated_at IS NOT NULL),
                ADD CONSTRAINT reviews_stars_check CHECK (author_side <> 'patient' OR rating IS NOT NULL),
                ADD CONSTRAINT reviews_public_words_check CHECK (
                    comment IS NULL OR (status = 'approved' AND author_side = 'patient' AND comment_enc IS NOT NULL)),
                ADD CONSTRAINT reviews_words_left_out_check CHECK (
                    status <> 'approved' OR author_side <> 'patient' OR comment_enc IS NULL OR num_nonnulls(comment, words_left_out) = 1),
                ADD CONSTRAINT reviews_taken_down_check CHECK (taken_down_at IS NULL OR status IN ('rejected','withdrawn')),
                ADD CONSTRAINT reviews_counted_check CHECK (counted_at IS NULL OR author_side = 'patient');
            -- Q: the published words of a doctor, newest first (also serves the doctor_id foreign key for what is shown).
            CREATE INDEX reviews_doctor_public_index ON reviews (doctor_id, moderated_at DESC, id DESC) WHERE status = 'approved' AND author_side = 'patient';
            -- Q: what came or went since the last count of a doctor.
            CREATE INDEX reviews_uncounted_index ON reviews (doctor_id) WHERE author_side = 'patient' AND (status = 'approved') <> (counted_at IS NOT NULL);
            -- Q: what was decided, newest first, and the numbers of a time for the admins.
            CREATE INDEX reviews_moderated_at_index ON reviews (moderated_at DESC, id DESC) WHERE moderated_at IS NOT NULL;
            -- Q: whom do we ask how it was (every minute)?
            CREATE INDEX consults_closed_at_index ON consults (closed_at) WHERE status = 'closed';

            CREATE TABLE doctor_ratings (
                doctor_id uuid NOT NULL PRIMARY KEY REFERENCES doctors (id) ON DELETE CASCADE,
                reviews integer NOT NULL,
                stars integer NOT NULL,
                changed_on date NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT doctor_ratings_reviews_check CHECK (reviews >= 0),
                CONSTRAINT doctor_ratings_stars_check CHECK (stars BETWEEN reviews AND reviews * 5)
            );

            -- One human with two logins has the same number on both. An empty $author asks about the doctor alone.
            CREATE OR REPLACE FUNCTION review_party(login uuid, author uuid, doctor uuid) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT EXISTS (
                    SELECT 1 FROM users me JOIN users other ON other.id = me.id OR other.phone_hash = me.phone_hash
                     WHERE me.id = login AND (other.id = author OR other.id IN (SELECT d.user_id FROM doctors d WHERE d.id = doctor)));
            $$;

            CREATE OR REPLACE FUNCTION reviews_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE c record;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    PERFORM support_case_may_go('reviews', OLD.created_at, (SELECT person_id FROM consults WHERE id = OLD.consult_id), OLD.consult_id, OLD.author_user_id, NULL);
                    RETURN OLD;
                END IF;

                IF TG_OP = 'INSERT' THEN
                    -- Nobody changes how the consult ended while its review is written.
                    SELECT doctor_id, status, started_at, ended_at, close_kind INTO c FROM consults WHERE id = NEW.consult_id FOR SHARE;
                    IF NOT FOUND OR c.status <> 'closed' OR c.started_at IS NULL OR c.ended_at IS NULL OR c.close_kind = 'unable_to_complete' OR c.doctor_id IS NULL THEN
                        RAISE EXCEPTION 'review of consult %: it was not held to its end', NEW.consult_id USING ERRCODE = 'restrict_violation';
                    END IF;
                    NEW.doctor_id := c.doctor_id;
                    IF NEW.author_side = 'patient' AND review_party(NEW.author_user_id, NULL, c.doctor_id) THEN
                        RAISE EXCEPTION 'review of consult %: nobody rates themselves', NEW.consult_id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.author_side = 'doctor' AND NOT EXISTS (SELECT 1 FROM doctors d WHERE d.id = c.doctor_id AND d.user_id = NEW.author_user_id) THEN
                        RAISE EXCEPTION 'review of consult %: only its doctor writes the side of the doctor', NEW.consult_id USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF NEW.status <> 'pending' OR num_nonnulls(NEW.comment, NEW.words_left_out, NEW.moderated_by, NEW.moderated_at, NEW.reject_reason, NEW.taken_down_at, NEW.counted_at) > 0 THEN
                        RAISE EXCEPTION 'review of consult %: a new one waits', NEW.consult_id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF NEW.consult_id IS DISTINCT FROM OLD.consult_id OR NEW.doctor_id IS DISTINCT FROM OLD.doctor_id OR NEW.author_user_id IS DISTINCT FROM OLD.author_user_id
                   OR NEW.author_side IS DISTINCT FROM OLD.author_side OR NEW.rating IS DISTINCT FROM OLD.rating OR NEW.created_at IS DISTINCT FROM OLD.created_at
                   OR (NEW.comment_enc IS NOT NULL AND NEW.comment_enc IS DISTINCT FROM OLD.comment_enc) THEN
                    RAISE EXCEPTION 'review %: what was given never changes', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'pending' AND NEW.status IN ('approved','rejected','withdrawn'))
                    OR (OLD.status = 'approved' AND NEW.status IN ('rejected','withdrawn'))
                    OR (OLD.status = 'rejected' AND NEW.status IN ('approved','withdrawn'))) THEN
                    RAISE EXCEPTION 'review % may not move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.comment IS NOT NULL AND NEW.comment IS DISTINCT FROM OLD.comment AND NOT (OLD.status <> 'approved' AND NEW.status = 'approved') THEN
                    RAISE EXCEPTION 'review %: public words come with the approval and only go away', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NEW.status IN ('approved','rejected')
                   AND (NEW.moderated_by IS NULL OR NOT support_has_role(NEW.moderated_by, ARRAY['ADM','OPS']) OR review_party(NEW.moderated_by, OLD.author_user_id, OLD.doctor_id)) THEN
                    RAISE EXCEPTION 'review %: a person of ours decides, never the author or the doctor', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.counted_at IS NOT NULL AND NEW.counted_at IS DISTINCT FROM OLD.counted_at AND NEW.status <> 'approved' THEN
                    RAISE EXCEPTION 'review %: only an approved one is counted', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER reviews_guard BEFORE INSERT OR UPDATE OR DELETE ON reviews
                FOR EACH ROW EXECUTE FUNCTION reviews_guard();
            SQL);
    }

    /** Stops while a row says what the old table could not hold: nothing is lost silently. */
    public function down(): void
    {
        $this->stopWhen('SELECT nullif(count(*), 0) FROM reviews WHERE comment_enc IS NOT NULL', 'kept words');
        $this->stopWhen("SELECT nullif(count(*), 0) FROM reviews WHERE status = 'withdrawn'", 'reviews that were taken back');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER reviews_guard ON reviews;
            DROP FUNCTION reviews_guard();
            DROP FUNCTION review_party(uuid, uuid, uuid);
            DROP TABLE doctor_ratings;
            DROP INDEX consults_closed_at_index, reviews_doctor_public_index, reviews_uncounted_index, reviews_moderated_at_index;
            ALTER TABLE reviews
                DROP CONSTRAINT reviews_stars_check, DROP CONSTRAINT reviews_public_words_check, DROP CONSTRAINT reviews_words_left_out_check,
                DROP CONSTRAINT reviews_taken_down_check, DROP CONSTRAINT reviews_counted_check,
                DROP CONSTRAINT reviews_status_check, DROP CONSTRAINT reviews_moderated_check,
                DROP COLUMN doctor_id, DROP COLUMN comment_enc, DROP COLUMN words_left_out, DROP COLUMN taken_down_at, DROP COLUMN counted_at,
                ADD CONSTRAINT reviews_status_check CHECK (status IN ('pending','approved','rejected')),
                ADD CONSTRAINT reviews_moderated_check CHECK (status = 'pending' OR moderated_at IS NOT NULL);
            SQL);
    }

    /** What stands open today is sealed; it stays readable only where it was approved from a patient. */
    private function sealWords(): void
    {
        do {
            $rows = DB::table('reviews')->whereNotNull('comment')->whereNull('comment_enc')->orderBy('id')->limit(self::AT_ONCE)->get(['id', 'comment', 'status', 'author_side']);
            foreach ($rows as $row) {
                DB::table('reviews')->where('id', $row->id)->update([
                    'comment_enc' => Crypt::encryptString($row->comment),
                    'comment' => $row->status === 'approved' && $row->author_side === 'patient' ? $row->comment : null,
                ]);
            }
        } while ($rows->count() === self::AT_ONCE);
    }

    /** $sql answers what is in the way, or null. */
    private function stopWhen(string $sql, string $why): void
    {
        $held = DB::scalar($sql);
        if ($held !== null) {
            throw new RuntimeException("migration 015030 stops, nothing was changed: {$why} ({$held})");
        }
    }
};
