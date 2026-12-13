<?php

declare(strict_types=1);

use App\Core\Database\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M15 Website and apps (spec/02 section 16) and M16 Health videos (section 17, CR-11), plan-WP-05 decisions 13 to 15
 * as amended by review R21 and R24.
 *
 * app_versions (FR-WEB-05, 08): versions are x.y.z (decision 15) and the minimum is not above the latest, compared as
 *   numbers (1.9.0 < 1.10.0). R21: `app.min_version` (setting) and `min_supported_version` (this table) hold one fact
 *   twice; this table wins for the update screen, the setting is read only by the 426 middleware; WP-15 reconciles.
 *
 * health_videos:
 * - born `draft` (insert guard), then a status machine (decision 13): draft -> processing -> in_review | published |
 *   failed; in_review -> published | rejected; published -> unpublished; unpublished -> in_review; rejected -> draft;
 *   failed -> processing. A company video never goes to in_review.
 * - `published` only when both renditions (standard, low_data) are `ready`. The renditions guard makes a no-op UPDATE
 *   of the video row, so a publish and a rendition leaving `ready` serialise on that row (repo CLAUDE.md: an UPDATE,
 *   not a lock, so REPEATABLE READ gets a serialization error; proven on two committing connections in the test).
 * - R24: the reviewer is not the uploader (CHECK, NULL-safe).
 * - state CHECKs: published needs published_at; unpublished needs unpublished_at, unpublished_by and a reason; rejected
 *   needs a review note (spec); in_review needs submitted_at; duration > 0 when known; play_count >= 0.
 * health_video_renditions: UNIQUE (video_id, kind); video_id and kind never change; a rendition of a published video
 *   is never deleted, never leaves `ready` and keeps its playlist file (R24). CASCADE from the video (spec).
 * health_video_reports: one open report per person per video (spec); born open; open -> dismissed | actioned, final.
 * health_video_events: APPEND-ONLY, PARTITIONED monthly on occurred_at (config core.partitions), PK (id, occurred_at),
 *   no DEFAULT partition, no FK (decision 4 exception), BRIN on occurred_at (Q: the nightly totals job reads a day).
 *
 * Departures beyond the plan, each a named rule and tested:
 * - app_versions.store_url must be https (a store link the apps open; no javascript: or plain http).
 * - health_video_topics.key is lower snake case (it is a stable code, like the other keys).
 * - unpublished -> published is allowed for a COMPANY video (decision 13 plus "never in_review" would leave an
 *   unpublished company video with no way back; the company path skips review everywhere else).
 * - leaving in_review needs reviewed_by and a reviewed_at not before submitted_at, and every new review round needs a
 *   newer submitted_at, so the review of an earlier upload can never publish a new one.
 * - publisher_type, doctor_id and uploaded_by never change (R24 would be void if uploaded_by could move after review);
 *   source_file_id changes only in draft or failed (published or reviewed content is never swapped silently).
 * - a published video is never deleted (it leaves by unpublish); TRUNCATE of videos and renditions is refused.
 * - unpublished_by is RESTRICT, not SET NULL (decision 4 says SET NULL for a nullable user column, but an unpublished
 *   video must name who did it, so SET NULL could only fail as a CHECK error). reviewed_by and handled_by keep SET NULL.
 * - renditions: height and bitrate > 0; ready needs its playlist file; failed needs an error text.
 * - reports: handled (dismissed, actioned) needs handled_at and, on the move, handled_by; open has no handled_at;
 *   video, reporter, reason and note never change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE app_versions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                app text NOT NULL,
                platform text NOT NULL,
                latest_version text NOT NULL,
                min_supported_version text NOT NULL,
                store_url text NULL,
                notes_en text NULL,
                notes_bn text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT app_versions_app_platform_unique UNIQUE (app, platform),
                CONSTRAINT app_versions_app_check CHECK (app IN ('patient_app','doctor_app')),
                CONSTRAINT app_versions_platform_check CHECK (platform IN ('android','ios')),
                CONSTRAINT app_versions_latest_version_check CHECK (latest_version ~ '^\d+\.\d+\.\d+$'),
                CONSTRAINT app_versions_min_supported_version_check CHECK (min_supported_version ~ '^\d+\.\d+\.\d+$'),
                -- CASE, so a malformed version is reported by its own check and never reaches the cast; numeric, so a
                -- long number cannot overflow.
                CONSTRAINT app_versions_min_not_above_latest_check CHECK (CASE
                    WHEN latest_version ~ '^\d+\.\d+\.\d+$' AND min_supported_version ~ '^\d+\.\d+\.\d+$'
                    THEN string_to_array(min_supported_version, '.')::numeric[] <= string_to_array(latest_version, '.')::numeric[]
                    ELSE true END),
                CONSTRAINT app_versions_store_url_check CHECK (store_url ~ '^https://')
            );

            CREATE TABLE health_video_topics (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                key text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                sort smallint NOT NULL,
                is_active boolean NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_video_topics_key_unique UNIQUE (key),
                CONSTRAINT health_video_topics_key_check CHECK (key ~ '^[a-z][a-z0-9_]{1,63}$')
            );

            CREATE TABLE health_videos (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                publisher_type text NOT NULL,
                doctor_id uuid NULL,
                uploaded_by uuid NOT NULL,
                topic_id uuid NOT NULL,
                language text NOT NULL,
                title text NOT NULL,
                description text NULL,
                cover_file_id uuid NULL,
                source_file_id uuid NOT NULL,
                duration_seconds integer NULL,
                status text NOT NULL,
                submitted_at timestamptz(6) NULL,
                reviewed_at timestamptz(6) NULL,
                published_at timestamptz(6) NULL,
                unpublished_at timestamptz(6) NULL,
                reviewed_by uuid NULL,
                unpublished_by uuid NULL,
                review_note text NULL,
                unpublish_reason text NULL,
                play_count bigint NOT NULL DEFAULT 0,
                is_sample boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_videos_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_uploaded_by_foreign FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_topic_id_foreign FOREIGN KEY (topic_id) REFERENCES health_video_topics (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_cover_file_id_foreign FOREIGN KEY (cover_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_source_file_id_foreign FOREIGN KEY (source_file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_reviewed_by_foreign FOREIGN KEY (reviewed_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT health_videos_unpublished_by_foreign FOREIGN KEY (unpublished_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_videos_publisher_type_check CHECK (publisher_type IN ('doctor','company')),
                CONSTRAINT health_videos_doctor_check CHECK ((publisher_type = 'doctor') = (doctor_id IS NOT NULL)),
                CONSTRAINT health_videos_language_check CHECK (language IN ('bn','en')),
                CONSTRAINT health_videos_title_check CHECK (char_length(title) BETWEEN 3 AND 120),
                CONSTRAINT health_videos_duration_seconds_check CHECK (duration_seconds > 0),
                CONSTRAINT health_videos_status_check CHECK (status IN
                    ('draft','processing','in_review','published','rejected','unpublished','failed')),
                CONSTRAINT health_videos_review_note_check CHECK (status <> 'rejected' OR review_note IS NOT NULL),
                CONSTRAINT health_videos_unpublish_reason_check CHECK (status <> 'unpublished' OR unpublish_reason IS NOT NULL),
                CONSTRAINT health_videos_published_check CHECK (status <> 'published' OR published_at IS NOT NULL),
                CONSTRAINT health_videos_unpublished_check CHECK (
                    status <> 'unpublished' OR (unpublished_at IS NOT NULL AND unpublished_by IS NOT NULL)),
                CONSTRAINT health_videos_in_review_check CHECK (status <> 'in_review' OR submitted_at IS NOT NULL),
                CONSTRAINT health_videos_reviewer_check CHECK (reviewed_by IS NULL OR reviewed_by <> uploaded_by),
                CONSTRAINT health_videos_play_count_check CHECK (play_count >= 0)
            );
            -- Q: patient topic list.
            CREATE INDEX health_videos_status_topic_language_published_index
                ON health_videos (status, topic_id, language, published_at DESC);
            -- Q: doctor My videos (also serves the doctor_id foreign key).
            CREATE INDEX health_videos_doctor_created_index ON health_videos (doctor_id, created_at DESC);
            -- Q: admin review queue.
            CREATE INDEX health_videos_review_queue_index ON health_videos (status, submitted_at) WHERE status = 'in_review';
            -- Q: video search.
            CREATE INDEX health_videos_title_trgm_index ON health_videos USING gin (title gin_trgm_ops);
            CREATE INDEX health_videos_topic_id_index ON health_videos (topic_id);
            CREATE INDEX health_videos_uploaded_by_index ON health_videos (uploaded_by);
            CREATE INDEX health_videos_cover_file_id_index ON health_videos (cover_file_id);
            CREATE INDEX health_videos_source_file_id_index ON health_videos (source_file_id);
            CREATE INDEX health_videos_reviewed_by_index ON health_videos (reviewed_by);
            CREATE INDEX health_videos_unpublished_by_index ON health_videos (unpublished_by);

            CREATE TABLE health_video_renditions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NOT NULL,
                kind text NOT NULL,
                file_id uuid NULL,
                height smallint NOT NULL,
                bitrate_kbps integer NOT NULL,
                status text NOT NULL,
                error text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the video_id foreign key.
                CONSTRAINT health_video_renditions_video_kind_unique UNIQUE (video_id, kind),
                CONSTRAINT health_video_renditions_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE CASCADE,
                CONSTRAINT health_video_renditions_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_renditions_kind_check CHECK (kind IN ('standard','low_data')),
                CONSTRAINT health_video_renditions_status_check CHECK (status IN ('processing','ready','failed')),
                CONSTRAINT health_video_renditions_height_check CHECK (height > 0),
                CONSTRAINT health_video_renditions_bitrate_kbps_check CHECK (bitrate_kbps > 0),
                CONSTRAINT health_video_renditions_ready_file_check CHECK (status <> 'ready' OR file_id IS NOT NULL),
                CONSTRAINT health_video_renditions_failed_error_check CHECK (status <> 'failed' OR error IS NOT NULL)
            );
            CREATE INDEX health_video_renditions_file_id_index ON health_video_renditions (file_id);

            CREATE TABLE health_video_reports (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NOT NULL,
                reporter_user_id uuid NOT NULL,
                reason text NOT NULL,
                note text NULL,
                status text NOT NULL,
                handled_by uuid NULL,
                handled_at timestamptz(6) NULL,
                action_note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_video_reports_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_reports_reporter_user_id_foreign FOREIGN KEY (reporter_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_reports_handled_by_foreign FOREIGN KEY (handled_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT health_video_reports_reason_check CHECK (reason IN
                    ('wrong_information','unsafe_advice','offensive','not_health','other')),
                CONSTRAINT health_video_reports_note_check CHECK (char_length(note) <= 500),
                CONSTRAINT health_video_reports_status_check CHECK (status IN ('open','dismissed','actioned')),
                CONSTRAINT health_video_reports_handled_check CHECK (status NOT IN ('dismissed','actioned') OR handled_at IS NOT NULL),
                CONSTRAINT health_video_reports_open_check CHECK (status <> 'open' OR handled_at IS NULL)
            );
            -- One open report per person per video (spec).
            CREATE UNIQUE INDEX health_video_reports_one_open_unique ON health_video_reports (video_id, reporter_user_id)
                WHERE status = 'open';
            -- Q: admin reports queue.
            CREATE INDEX health_video_reports_status_created_index ON health_video_reports (status, created_at);
            -- The partial UNIQUE above cannot serve the RESTRICT check for handled reports.
            CREATE INDEX health_video_reports_video_id_index ON health_video_reports (video_id);
            CREATE INDEX health_video_reports_reporter_user_id_index ON health_video_reports (reporter_user_id);
            CREATE INDEX health_video_reports_handled_by_index ON health_video_reports (handled_by);

            CREATE TABLE health_video_events (
                id uuid NOT NULL DEFAULT uuidv7(),
                occurred_at timestamptz(6) NOT NULL,
                video_id uuid NOT NULL,
                user_id uuid NULL,
                event text NOT NULL,
                low_data boolean NOT NULL,
                surface text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                PRIMARY KEY (id, occurred_at),
                CONSTRAINT health_video_events_event_check CHECK (event IN ('play','complete')),
                CONSTRAINT health_video_events_surface_check CHECK (surface IN ('patient_app','patient_web'))
            ) PARTITION BY RANGE (occurred_at);
            -- Q: the nightly job totals one day into daily_metrics and play_count.
            CREATE INDEX health_video_events_occurred_at_brin ON health_video_events USING brin (occurred_at);
            CREATE TRIGGER health_video_events_append_only BEFORE UPDATE OR DELETE ON health_video_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            -- Statement triggers are not cloned to partitions; the Partitions tool gives each month its own.
            CREATE TRIGGER health_video_events_no_truncate BEFORE TRUNCATE ON health_video_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE OR REPLACE FUNCTION health_videos_refuse_truncate() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '%: TRUNCATE refused (a published video and its streams are guarded row by row)', TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;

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
            CREATE TRIGGER health_videos_guard BEFORE INSERT OR UPDATE ON health_videos
                FOR EACH ROW EXECUTE FUNCTION health_videos_guard();

            CREATE OR REPLACE FUNCTION health_videos_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'published' THEN
                    RAISE EXCEPTION 'health video % is published: unpublish it before it can be removed', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER health_videos_delete_guard BEFORE DELETE ON health_videos
                FOR EACH ROW EXECUTE FUNCTION health_videos_delete_guard();
            CREATE TRIGGER health_videos_no_truncate BEFORE TRUNCATE ON health_videos
                FOR EACH STATEMENT EXECUTE FUNCTION health_videos_refuse_truncate();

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
            CREATE TRIGGER health_video_renditions_guard BEFORE UPDATE OR DELETE ON health_video_renditions
                FOR EACH ROW EXECUTE FUNCTION health_video_renditions_guard();
            CREATE TRIGGER health_video_renditions_no_truncate BEFORE TRUNCATE ON health_video_renditions
                FOR EACH STATEMENT EXECUTE FUNCTION health_videos_refuse_truncate();

            CREATE OR REPLACE FUNCTION health_video_reports_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- An unknown status falls through to health_video_reports_status_check.
                    IF NEW.status IN ('dismissed','actioned') THEN
                        RAISE EXCEPTION 'a video report is created open, not %', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.video_id, NEW.reporter_user_id, NEW.reason, NEW.note)
                   IS DISTINCT FROM (OLD.video_id, OLD.reporter_user_id, OLD.reason, OLD.note) THEN
                    RAISE EXCEPTION 'health_video_reports: video_id, reporter_user_id, reason and note never change'
                        USING ERRCODE = 'check_violation';
                END IF;

                IF OLD.status <> 'open' THEN
                    -- Final. Only the handler may disappear (users FK SET NULL when that login is removed).
                    IF (NEW.status, NEW.handled_at, NEW.action_note) IS DISTINCT FROM (OLD.status, OLD.handled_at, OLD.action_note)
                       OR (NEW.handled_by IS DISTINCT FROM OLD.handled_by AND NEW.handled_by IS NOT NULL) THEN
                        RAISE EXCEPTION 'video report % is %: it is final', OLD.id, OLD.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                -- From open: an unknown status falls through to the CHECK; a missing handled_at to health_video_reports_handled_check.
                IF NEW.status IN ('dismissed','actioned') AND NEW.handled_by IS NULL THEN
                    RAISE EXCEPTION 'handling a video report needs handled_by'
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER health_video_reports_guard BEFORE INSERT OR UPDATE ON health_video_reports
                FOR EACH ROW EXECUTE FUNCTION health_video_reports_guard();
            SQL);

        // Real clock here: core.partitions.first_month through this month plus the months ahead.
        app(Partitions::class)->ensureFromFirstMonth('health_video_events');
    }

    public function down(): void
    {
        // Dropping the partitioned parent drops its partitions too; dropping a table drops its triggers.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS health_video_events;
            DROP TABLE IF EXISTS health_video_reports;
            DROP TABLE IF EXISTS health_video_renditions;
            DROP TABLE IF EXISTS health_videos;
            DROP TABLE IF EXISTS health_video_topics;
            DROP TABLE IF EXISTS app_versions;
            DROP FUNCTION IF EXISTS health_video_reports_guard();
            DROP FUNCTION IF EXISTS health_video_renditions_guard();
            DROP FUNCTION IF EXISTS health_videos_delete_guard();
            DROP FUNCTION IF EXISTS health_videos_guard();
            DROP FUNCTION IF EXISTS health_videos_refuse_truncate();
            SQL);
    }
};
