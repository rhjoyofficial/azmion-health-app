<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The states of a health video (plan-WP-23 "Database first", 023000; decisions 3, 7, 11 to 13, 17, 18, 24 and 26).
 *
 * - `ready`: both versions exist and the doctor has not sent the video yet. A review begins there and nowhere else.
 * - source_file_id may be empty until the film has arrived. The film arrives once, in processing; it goes only in the move
 *   to draft ("another film"), together with its length, its picture and its subtitles.
 * - What a person approves or watches does not move: nothing in a doctor's video changes in in_review and published, and no
 *   version changes in ready, in_review and published.
 * - A review counts for one film and one round: its two fields are written when a review ends and are empty before the next
 *   one. So a published doctor's video with reviewed_at was reviewed with exactly this film.
 * - health_video_waits_for_person(): what staff took off comes back only through a person. 023020 adds "sent back", which it
 *   reads in the record of the reviews. The Actions ask the same function.
 * - The public switch needs subtitles when somebody speaks, and the doctor's yes.
 * - person_shown_at (decision 31): staff said that the film shows a person who may not be shown. Written once; from then on the
 *   video never leaves its state. person_shown_reason is there when it was said later than "sent back" or "taken off", which have
 *   a reason of their own. The files go a little later, or when a legal hold ends (files_removed_at).
 * - A doctor who took a video back, or opened it again, has it in `ready`. When its film was sent before, staff have seen it, so
 *   the mark still reaches it: ready to rejected, in the one statement that writes the mark. health_video_film_was_sent() reads
 *   the promises, which come with 023020.
 * - health_video_film_is_closed(): a film with that mark is never published again, also not in another video with the same bytes
 *   (decision 18). The Actions ask the same function and say why.
 */
return new class extends Migration
{
    /** A count, and a yes or no to the website, change nothing a reviewer has watched: an open answer stays valid. */
    private const array NOT_VERSIONED = ['id', 'created_at', 'updated_at', 'play_count', 'public_allowed', 'is_public'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE health_videos
                ALTER COLUMN source_file_id DROP NOT NULL,
                ADD COLUMN fail_code text NULL,
                ADD COLUMN has_speech boolean NOT NULL DEFAULT true,
                ADD COLUMN caption_file_id uuid NULL,
                ADD COLUMN public_allowed boolean NOT NULL DEFAULT false,
                ADD COLUMN source_removed_at timestamptz(6) NULL,
                ADD COLUMN files_removed_at timestamptz(6) NULL,
                ADD COLUMN person_shown_at timestamptz(6) NULL,
                ADD COLUMN person_shown_reason text NULL;

            -- The sample videos have no sound; the public ones among them would break the rule about subtitles.
            UPDATE health_videos SET has_speech = false WHERE is_sample;
            -- Nothing wrote a reason before this migration.
            UPDATE health_videos SET fail_code = 'damaged' WHERE status = 'failed';

            ALTER TABLE health_videos
                DROP CONSTRAINT health_videos_status_check,
                ADD CONSTRAINT health_videos_status_check CHECK (status IN
                    ('draft','processing','ready','in_review','published','rejected','unpublished','failed')),
                -- The mark brings no note of a reviewer; its reason has a column of its own.
                DROP CONSTRAINT health_videos_review_note_check,
                ADD CONSTRAINT health_videos_review_note_check CHECK (status <> 'rejected' OR review_note IS NOT NULL OR person_shown_at IS NOT NULL),
                ADD CONSTRAINT health_videos_caption_file_id_foreign FOREIGN KEY (caption_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                ADD CONSTRAINT health_videos_source_check CHECK (source_file_id IS NOT NULL OR status IN ('draft','processing','failed')),
                ADD CONSTRAINT health_videos_fail_code_check CHECK ((status = 'failed') = (fail_code IS NOT NULL)),
                -- The same list stands in health_video_runs and in App\Modules\Education\Support\FailCode.
                ADD CONSTRAINT health_videos_fail_code_list_check CHECK (fail_code IN
                    ('not_a_film','wrong_kind','too_long','too_short','damaged','too_heavy','time_up','result_too_big','memory_up',
                     'result_refused','cutter_lost','given_up','film_closed')),
                ADD CONSTRAINT health_videos_source_removed_check CHECK (source_removed_at IS NULL OR source_file_id IS NOT NULL),
                ADD CONSTRAINT health_videos_files_removed_check CHECK (files_removed_at IS NULL OR status IN ('rejected','unpublished')),
                ADD CONSTRAINT health_videos_person_shown_check CHECK (person_shown_at IS NULL OR status IN ('rejected','unpublished')),
                ADD CONSTRAINT health_videos_person_shown_reason_check CHECK (person_shown_reason IS NULL
                    OR (person_shown_at IS NOT NULL AND char_length(btrim(person_shown_reason)) >= 5 AND char_length(person_shown_reason) <= 500)),
                ADD CONSTRAINT health_videos_switch_captions_check CHECK (NOT is_public OR NOT has_speech OR caption_file_id IS NOT NULL),
                ADD CONSTRAINT health_videos_switch_doctor_yes_check CHECK (NOT is_public OR publisher_type = 'company' OR public_allowed);

            CREATE INDEX health_videos_caption_file_id_index ON health_videos (caption_file_id);
            -- Q: patient list of one language, all topics, newest first.
            CREATE INDEX health_videos_list_index ON health_videos (language, published_at DESC, id DESC) WHERE status = 'published';
            -- Q: library of the staff, newest first; its filters read along it.
            CREATE INDEX health_videos_library_index ON health_videos (created_at DESC, id DESC);
            -- Q: the night job looks for videos nobody touched for long.
            CREATE INDEX health_videos_unused_index ON health_videos (updated_at) WHERE status NOT IN ('published','in_review');
            -- Q: the hourly job that removes the films that show a person.
            CREATE INDEX health_videos_person_shown_index ON health_videos (id) WHERE person_shown_at IS NOT NULL AND files_removed_at IS NULL;
            -- Q: video search. The query compares the normal form (a Bangla letter with a dot is one sign or two), so the index has it.
            CREATE INDEX health_videos_title_nfc_trgm_index ON health_videos USING gin (normalize(title, NFC) gin_trgm_ops);
            DROP INDEX health_videos_title_trgm_index;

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

            -- Ask it inside the transaction that publishes. A no-op UPDATE of every other video with the same film, not only a lock:
            -- a mark that is on its way is waited for, a later one waits for us, and at REPEATABLE READ the later of the two gets a
            -- serialization error (repo CLAUDE.md). The answer is a statement of its own: at READ COMMITTED it reads afresh.
            CREATE OR REPLACE FUNCTION health_video_film_is_closed(video uuid, film uuid) RETURNS boolean
            LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE health_videos SET updated_at = updated_at
                    WHERE id <> video AND source_file_id IN (SELECT same.id FROM files mine JOIN files same ON same.sha256 = mine.sha256 WHERE mine.id = film);

                RETURN EXISTS (SELECT 1 FROM health_videos v JOIN files same ON same.id = v.source_file_id JOIN files mine ON mine.sha256 = same.sha256
                    WHERE mine.id = film AND v.person_shown_at IS NOT NULL);
            END;
            $$;

            CREATE OR REPLACE FUNCTION health_videos_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                ready_streams integer;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- An unknown status falls through to health_videos_status_check.
                    IF NEW.status IN ('processing','ready','in_review','published','rejected','unpublished','failed') THEN
                        RAISE EXCEPTION 'a health video is created draft, not %: every later status goes through the status machine', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.publisher_type, NEW.doctor_id, NEW.uploaded_by) IS DISTINCT FROM (OLD.publisher_type, OLD.doctor_id, OLD.uploaded_by) THEN
                    RAISE EXCEPTION 'health_videos: publisher_type, doctor_id and uploaded_by never change'
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.person_shown_at IS NOT NULL THEN
                    IF (NEW.person_shown_at, NEW.person_shown_reason) IS DISTINCT FROM (OLD.person_shown_at, OLD.person_shown_reason) THEN
                        RAISE EXCEPTION 'health video %: the mark that a person is shown stays', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status THEN
                        RAISE EXCEPTION 'health video %: its film is closed, it stays %', OLD.id, OLD.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF OLD.files_removed_at IS NOT NULL
                   AND (NEW.status IS DISTINCT FROM OLD.status OR NEW.files_removed_at IS DISTINCT FROM OLD.files_removed_at) THEN
                    RAISE EXCEPTION 'health video %: its files are gone, it stays %', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.source_file_id IS DISTINCT FROM OLD.source_file_id
                   AND NOT (OLD.status = 'processing' AND OLD.source_file_id IS NULL)
                   AND NOT (NEW.status = 'draft' AND OLD.status <> 'draft') THEN
                    RAISE EXCEPTION 'health_videos: the film arrives once, in processing, and goes only when another film is chosen'
                        USING ERRCODE = 'check_violation';
                END IF;
                -- By the state before: also the statement that takes a video out changes nothing else in it.
                IF NEW.publisher_type = 'doctor' AND OLD.status IN ('in_review','published')
                   AND (NEW.title, NEW.description, NEW.topic_id, NEW.language, NEW.cover_file_id, NEW.caption_file_id, NEW.has_speech)
                       IS DISTINCT FROM
                       (OLD.title, OLD.description, OLD.topic_id, OLD.language, OLD.cover_file_id, OLD.caption_file_id, OLD.has_speech) THEN
                    RAISE EXCEPTION 'health video % is %: nothing in it changes, take it off first', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NEW.status = 'in_review' AND NEW.publisher_type = 'company' THEN
                        RAISE EXCEPTION 'health video %: a company video is never reviewed', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NOT ((OLD.status = 'draft' AND NEW.status = 'processing')
                        OR (OLD.status = 'processing' AND NEW.status = 'failed')
                        OR (OLD.status = 'processing' AND NEW.status = CASE NEW.publisher_type WHEN 'company' THEN 'published' ELSE 'ready' END)
                        OR (OLD.status = 'failed' AND NEW.status IN ('processing','draft'))
                        OR (OLD.status = 'ready' AND NEW.status IN ('in_review','published','draft'))
                        OR (OLD.status = 'ready' AND NEW.status = 'rejected' AND NEW.person_shown_at IS NOT NULL
                            AND health_video_film_was_sent(OLD.id, OLD.source_file_id))
                        OR (OLD.status = 'in_review' AND NEW.status IN ('published','rejected','ready'))
                        OR (OLD.status = 'rejected' AND NEW.status IN ('ready','draft'))
                        OR (OLD.status = 'published' AND NEW.status = 'unpublished')
                        OR (OLD.status = 'unpublished' AND NEW.status = 'draft')
                        OR (OLD.status = 'unpublished' AND NEW.status = CASE NEW.publisher_type WHEN 'company' THEN 'published' ELSE 'ready' END)) THEN
                        RAISE EXCEPTION 'health video % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                -- An emptied reviewed_by alone is the login that was removed (ON DELETE SET NULL).
                IF NEW.publisher_type = 'doctor'
                   AND ((NEW.reviewed_at IS NOT NULL AND NEW.reviewed_at IS DISTINCT FROM OLD.reviewed_at)
                     OR (NEW.reviewed_by IS NOT NULL AND NEW.reviewed_by IS DISTINCT FROM OLD.reviewed_by))
                   AND NOT (OLD.status = 'in_review' AND NEW.status IN ('published','rejected')) THEN
                    RAISE EXCEPTION 'health video %: the review fields are written only when a review ends', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.unpublished_at, NEW.unpublished_by) IS DISTINCT FROM (OLD.unpublished_at, OLD.unpublished_by)
                   AND NOT (NEW.status IS DISTINCT FROM OLD.status AND NEW.status IN ('unpublished','published')) THEN
                    RAISE EXCEPTION 'health video %: unpublished_at and unpublished_by change only when the video is taken off or published again', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;

                IF NEW.status IN ('draft','processing','ready') AND (NEW.reviewed_at IS NOT NULL OR NEW.reviewed_by IS NOT NULL) THEN
                    RAISE EXCEPTION 'health video %: an old review must not count, reviewed_at and reviewed_by are emptied on the way to %', OLD.id, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status = 'draft' AND num_nonnulls(NEW.source_file_id, NEW.duration_seconds, NEW.cover_file_id, NEW.caption_file_id) > 0 THEN
                    RAISE EXCEPTION 'health video %, another film: source_file_id, duration_seconds, cover_file_id and caption_file_id must be empty', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;

                -- A missing submitted_at is reported by health_videos_in_review_check.
                IF NEW.status = 'in_review' AND NEW.submitted_at IS NOT NULL AND OLD.submitted_at IS NOT NULL
                   AND NEW.submitted_at <= OLD.submitted_at THEN
                    RAISE EXCEPTION 'health video %: entering review needs a new submitted_at (an earlier review must not count)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status = 'in_review' AND NEW.status IN ('published','rejected')
                   AND (NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL OR NEW.submitted_at IS NULL OR NEW.reviewed_at < NEW.submitted_at) THEN
                    RAISE EXCEPTION 'health video %: leaving review needs reviewed_by and a reviewed_at not before submitted_at', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- By the names on the row before: emptying them in this very statement does not open the way.
                IF OLD.status = 'ready' AND NEW.status = 'published'
                   AND health_video_waits_for_person(OLD.id, OLD.uploaded_by, OLD.unpublished_by, OLD.unpublished_at) THEN
                    RAISE EXCEPTION 'health video %: staff took it off or sent it back: a person has to approve it', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status = 'published' AND health_video_film_is_closed(NEW.id, NEW.source_file_id) THEN
                    RAISE EXCEPTION 'health video %: its film shows a person who may not be shown, it is never published again', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status IN ('ready','published') THEN
                    -- A fresh read (READ COMMITTED takes a new snapshot per statement): a rendition that left `ready` and
                    -- committed while this UPDATE waited for the video row is seen here.
                    SELECT count(*) INTO ready_streams FROM health_video_renditions
                        WHERE video_id = NEW.id AND status = 'ready' AND kind IN ('standard','low_data');
                    IF ready_streams < 2 THEN
                        RAISE EXCEPTION 'health video % cannot be %: both renditions (standard and low_data) must be ready', OLD.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION health_video_renditions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                video_status text;
            BEGIN
                IF TG_OP = 'UPDATE' AND (NEW.video_id, NEW.kind) IS DISTINCT FROM (OLD.video_id, OLD.kind) THEN
                    RAISE EXCEPTION 'health_video_renditions: video_id and kind never change (a new stream is a new row)'
                        USING ERRCODE = 'check_violation';
                END IF;

                -- A no-op UPDATE, not only a lock: a video that becomes ready, is sent or published waits for this
                -- transaction, and at REPEATABLE READ the later of the two gets a serialization error (repo CLAUDE.md). When
                -- the video row is gone (the CASCADE of its own delete), nothing is left to guard.
                UPDATE health_videos SET updated_at = updated_at WHERE id = OLD.video_id RETURNING status INTO video_status;
                IF video_status IS NULL OR video_status NOT IN ('ready','in_review','published') THEN
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'rendition % of % video % cannot be deleted', OLD.id, video_status, OLD.video_id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status = 'ready' AND NEW.status <> 'ready' THEN
                    RAISE EXCEPTION 'rendition % (%): a ready rendition of a % video cannot leave ready', OLD.id, OLD.kind, video_status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.file_id IS DISTINCT FROM OLD.file_id THEN
                    RAISE EXCEPTION 'rendition % (%): the playlist file of a % video never changes', OLD.id, OLD.kind, video_status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);

        RowVersion::guard('health_videos', array_values(array_diff(Schema::getColumnListing('health_videos'), self::NOT_VERSIONED)));
        RowVersion::guard('health_video_topics');

        // Two topics with one name cannot be told apart in any list. Case, spaces and the way a letter is stored make no other name.
        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX health_video_topics_name_bn_unique ON health_video_topics (lower(regexp_replace(normalize(name_bn, NFC), '\s', '', 'g')));
            CREATE UNIQUE INDEX health_video_topics_name_en_unique ON health_video_topics (lower(regexp_replace(normalize(name_en, NFC), '\s', '', 'g')));
            SQL);
    }

    /** A video that waits to be sent becomes a draft and keeps its film; a video without a film has no place in the old table. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                without_film text;
                marked text;
            BEGIN
                SELECT string_agg(id::text, ', ' ORDER BY id) INTO without_film FROM health_videos WHERE source_file_id IS NULL;
                IF without_film IS NOT NULL THEN
                    RAISE EXCEPTION '% health video(s) without a film stand in the way: %',
                        (SELECT count(*) FROM health_videos WHERE source_file_id IS NULL), without_film;
                END IF;
                -- The old table knows no such mark: its doctor could watch and publish the film again.
                SELECT string_agg(id::text, ', ' ORDER BY id) INTO marked FROM health_videos WHERE person_shown_at IS NOT NULL AND files_removed_at IS NULL;
                IF marked IS NOT NULL THEN
                    RAISE EXCEPTION '% health video(s) that show a person who may not be shown still have their files: %. Let RemoveShownFilmsJob delete the files first (it waits while a legal hold stands on the uploader), then go back.',
                        (SELECT count(*) FROM health_videos WHERE person_shown_at IS NOT NULL AND files_removed_at IS NULL), marked;
                END IF;
            END;
            $$;
            SQL);

        DB::unprepared('DROP INDEX health_video_topics_name_bn_unique, health_video_topics_name_en_unique');
        RowVersion::unguard('health_video_topics');
        RowVersion::unguard('health_videos');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER health_videos_guard ON health_videos;
            UPDATE health_videos SET status = 'draft' WHERE status = 'ready';
            UPDATE health_videos SET review_note = coalesce(person_shown_reason, 'A person is shown who may not be shown')
                WHERE status = 'rejected' AND review_note IS NULL;

            CREATE INDEX health_videos_title_trgm_index ON health_videos USING gin (title gin_trgm_ops);
            DROP INDEX health_videos_title_nfc_trgm_index, health_videos_person_shown_index, health_videos_unused_index, health_videos_library_index,
                health_videos_list_index, health_videos_caption_file_id_index;

            ALTER TABLE health_videos
                DROP CONSTRAINT health_videos_switch_doctor_yes_check,
                DROP CONSTRAINT health_videos_switch_captions_check,
                DROP CONSTRAINT health_videos_person_shown_reason_check,
                DROP CONSTRAINT health_videos_person_shown_check,
                DROP CONSTRAINT health_videos_files_removed_check,
                DROP CONSTRAINT health_videos_source_removed_check,
                DROP CONSTRAINT health_videos_fail_code_list_check,
                DROP CONSTRAINT health_videos_fail_code_check,
                DROP CONSTRAINT health_videos_source_check,
                DROP CONSTRAINT health_videos_caption_file_id_foreign,
                DROP CONSTRAINT health_videos_review_note_check,
                DROP CONSTRAINT health_videos_status_check;
            ALTER TABLE health_videos
                DROP COLUMN person_shown_reason,
                DROP COLUMN person_shown_at,
                DROP COLUMN files_removed_at,
                DROP COLUMN source_removed_at,
                DROP COLUMN public_allowed,
                DROP COLUMN caption_file_id,
                DROP COLUMN has_speech,
                DROP COLUMN fail_code,
                ALTER COLUMN source_file_id SET NOT NULL,
                ADD CONSTRAINT health_videos_review_note_check CHECK (status <> 'rejected' OR review_note IS NOT NULL),
                ADD CONSTRAINT health_videos_status_check CHECK (status IN
                    ('draft','processing','in_review','published','rejected','unpublished','failed'));

            -- Both guards as 001800 wrote them.
            CREATE OR REPLACE FUNCTION health_videos_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                ready_streams integer;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- An unknown status falls through to health_videos_status_check.
                    IF NEW.status IN ('processing','in_review','published','rejected','unpublished','failed') THEN
                        RAISE EXCEPTION 'a health video is created draft, not %: every later status goes through the status machine', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.publisher_type, NEW.doctor_id, NEW.uploaded_by) IS DISTINCT FROM (OLD.publisher_type, OLD.doctor_id, OLD.uploaded_by) THEN
                    RAISE EXCEPTION 'health_videos: publisher_type, doctor_id and uploaded_by never change'
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.source_file_id IS DISTINCT FROM OLD.source_file_id AND OLD.status NOT IN ('draft','failed') THEN
                    RAISE EXCEPTION 'health_videos: the source file changes only in draft or failed, not in %', OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status IS NOT DISTINCT FROM OLD.status THEN
                    RETURN NEW;
                END IF;

                IF NEW.status = 'in_review' AND NEW.publisher_type = 'company' THEN
                    RAISE EXCEPTION 'health video %: a company video is never reviewed', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NOT ((OLD.status = 'draft' AND NEW.status = 'processing')
                    OR (OLD.status = 'processing' AND NEW.status IN ('in_review','published','failed'))
                    OR (OLD.status = 'in_review' AND NEW.status IN ('published','rejected'))
                    OR (OLD.status = 'published' AND NEW.status = 'unpublished')
                    OR (OLD.status = 'unpublished' AND NEW.status = 'in_review')
                    OR (OLD.status = 'unpublished' AND NEW.status = 'published' AND NEW.publisher_type = 'company')
                    OR (OLD.status = 'rejected' AND NEW.status = 'draft')
                    OR (OLD.status = 'failed' AND NEW.status = 'processing')) THEN
                    RAISE EXCEPTION 'health video % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;

                -- A missing submitted_at is reported by health_videos_in_review_check.
                IF NEW.status = 'in_review' AND NEW.submitted_at IS NOT NULL AND OLD.submitted_at IS NOT NULL
                   AND NEW.submitted_at <= OLD.submitted_at THEN
                    RAISE EXCEPTION 'health video %: entering review needs a new submitted_at (an earlier review must not count)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status = 'in_review'
                   AND (NEW.reviewed_by IS NULL OR NEW.reviewed_at IS NULL OR NEW.submitted_at IS NULL OR NEW.reviewed_at < NEW.submitted_at) THEN
                    RAISE EXCEPTION 'health video %: leaving review needs reviewed_by and a reviewed_at not before submitted_at', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.status = 'published' THEN
                    -- A fresh read (READ COMMITTED takes a new snapshot per statement): a rendition that left `ready` and
                    -- committed while this UPDATE waited for the video row is seen here.
                    SELECT count(*) INTO ready_streams FROM health_video_renditions
                        WHERE video_id = NEW.id AND status = 'ready' AND kind IN ('standard','low_data');
                    IF ready_streams < 2 THEN
                        RAISE EXCEPTION 'health video % cannot be published: both renditions (standard and low_data) must be ready', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION health_video_renditions_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                video_status text;
            BEGIN
                IF TG_OP = 'UPDATE' AND (NEW.video_id, NEW.kind) IS DISTINCT FROM (OLD.video_id, OLD.kind) THEN
                    RAISE EXCEPTION 'health_video_renditions: video_id and kind never change (a new stream is a new row)'
                        USING ERRCODE = 'check_violation';
                END IF;

                -- A no-op UPDATE, not only a lock: a publish of this video waits for this transaction, and at
                -- REPEATABLE READ the later of the two gets a serialization error (repo CLAUDE.md). When the video row
                -- is gone (the CASCADE of its own delete), nothing is left to guard.
                UPDATE health_videos SET updated_at = updated_at WHERE id = OLD.video_id RETURNING status INTO video_status;
                IF video_status IS DISTINCT FROM 'published' THEN
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'rendition % of published video % cannot be deleted', OLD.id, OLD.video_id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status = 'ready' AND NEW.status <> 'ready' THEN
                    RAISE EXCEPTION 'rendition % (%): a ready rendition of a published video cannot leave ready', OLD.id, OLD.kind
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.file_id IS DISTINCT FROM OLD.file_id THEN
                    RAISE EXCEPTION 'rendition % (%): the playlist file of a published video never changes', OLD.id, OLD.kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER health_videos_guard BEFORE INSERT OR UPDATE ON health_videos
                FOR EACH ROW EXECUTE FUNCTION health_videos_guard();
            DROP FUNCTION health_video_waits_for_person(uuid, uuid, uuid, timestamptz);
            DROP FUNCTION health_video_film_was_sent(uuid, uuid);
            DROP FUNCTION health_video_film_is_closed(uuid, uuid);
            SQL);
    }
};
