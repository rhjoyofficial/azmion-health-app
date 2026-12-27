<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * How a film arrives and how its two versions are made (plan-WP-23 "Database first", 023010; decisions 1 to 7).
 *
 * - health_video_uploads: one film on its way, in pieces. `open` takes pieces, `complete` has them all and waits for its run,
 *   `used` was put together and stored, `ended` came to nothing. One open or complete upload for each video, so the run
 *   knows which pieces are meant.
 *   waiting_since: since when the pieces wait because the disk is nearly full (decision 4); that time is added to expires_at.
 *   wording_version and promised_at: the promises of a company upload, given before the film exists (decision 16). They become
 *   a row of health_video_statements in the transaction that publishes the film, so a company video that was never published
 *   can still be deleted (decision 35).
 *   An upload outlives its video (video_id is empty then) until the month is over: it counts for the monthly number of its person,
 *   or deleting would give the number back. EndOldUploadsJob deletes it.
 * - health_video_upload_pieces: the key is (upload, number), so the same piece sent twice is one piece.
 * - health_video_runs: one row for each making of the versions of one film, up to three tries. The partial unique index on a
 *   constant allows ONE active run in the whole table: there is one folder and one cutter (decision 6). A restart of the
 *   server goes on from this row.
 *   seconds: the length of the film as the cutter read it before cutting; the time limit hangs on it. Not proven: the length
 *   people see comes from the finished versions. cutting_at: since when this try cuts.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE health_video_uploads (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NULL,
                user_id uuid NOT NULL,
                size_bytes bigint NOT NULL,
                piece_bytes integer NOT NULL,
                pieces integer NOT NULL,
                status text NOT NULL,
                expires_at timestamptz(6) NOT NULL,
                waiting_since timestamptz(6) NULL,
                wording_version text NULL,
                promised_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_video_uploads_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE SET NULL,
                CONSTRAINT health_video_uploads_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                -- Whoever deletes a video ends its upload first.
                CONSTRAINT health_video_uploads_without_video_check CHECK (video_id IS NOT NULL OR status NOT IN ('open','complete')),
                CONSTRAINT health_video_uploads_size_bytes_check CHECK (size_bytes > 0),
                CONSTRAINT health_video_uploads_piece_bytes_check CHECK (piece_bytes > 0),
                -- ceil(size / piece) in whole numbers. An empty film is reported by the check on its size.
                CONSTRAINT health_video_uploads_pieces_check CHECK (
                    piece_bytes <= 0 OR pieces = (size_bytes + piece_bytes - 1) / piece_bytes),
                CONSTRAINT health_video_uploads_status_check CHECK (status IN ('open','complete','used','ended')),
                CONSTRAINT health_video_uploads_promise_check CHECK ((wording_version IS NULL) = (promised_at IS NULL))
            );
            CREATE UNIQUE INDEX health_video_uploads_one_under_way_unique ON health_video_uploads (video_id) WHERE status IN ('open','complete');
            CREATE INDEX health_video_uploads_video_id_index ON health_video_uploads (video_id);
            -- Q: how many uploads this person opened in a month.
            CREATE INDEX health_video_uploads_user_created_index ON health_video_uploads (user_id, created_at DESC);
            -- Q: the job that ends old uploads.
            CREATE INDEX health_video_uploads_open_end_index ON health_video_uploads (expires_at) WHERE status = 'open';

            CREATE TABLE health_video_upload_pieces (
                upload_id uuid NOT NULL,
                number integer NOT NULL,
                file_id uuid NOT NULL,
                size_bytes integer NOT NULL,
                sha256 bytea NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                PRIMARY KEY (upload_id, number),
                CONSTRAINT health_video_upload_pieces_file_id_unique UNIQUE (file_id),
                CONSTRAINT health_video_upload_pieces_upload_id_foreign FOREIGN KEY (upload_id) REFERENCES health_video_uploads (id) ON DELETE CASCADE,
                CONSTRAINT health_video_upload_pieces_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_upload_pieces_number_check CHECK (number >= 1),
                CONSTRAINT health_video_upload_pieces_size_bytes_check CHECK (size_bytes > 0),
                CONSTRAINT health_video_upload_pieces_sha256_check CHECK (octet_length(sha256) = 32)
            );

            CREATE TABLE health_video_runs (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                video_id uuid NOT NULL,
                status text NOT NULL,
                tries smallint NOT NULL DEFAULT 0,
                started_at timestamptz(6) NULL,
                cutting_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                ended_by uuid NULL,
                fail_code text NULL,
                seconds integer NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT health_video_runs_video_id_foreign FOREIGN KEY (video_id) REFERENCES health_videos (id) ON DELETE CASCADE,
                CONSTRAINT health_video_runs_ended_by_foreign FOREIGN KEY (ended_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT health_video_runs_status_check CHECK (status IN ('waiting','fetching','cutting','checking','done','failed')),
                -- A try is counted when it begins; a run may be given up before its first.
                CONSTRAINT health_video_runs_tries_check CHECK (tries BETWEEN 0 AND 3 AND (tries > 0 OR status IN ('waiting','failed'))),
                CONSTRAINT health_video_runs_ended_check CHECK (status NOT IN ('waiting','fetching','cutting','checking','done','failed')
                    OR (status IN ('done','failed')) = (ended_at IS NOT NULL)),
                CONSTRAINT health_video_runs_fail_code_check CHECK ((status = 'failed') = (fail_code IS NOT NULL)),
                -- The same list as health_videos_fail_code_list_check.
                CONSTRAINT health_video_runs_fail_code_list_check CHECK (fail_code IN
                    ('not_a_film','wrong_kind','too_long','too_short','damaged','too_heavy','time_up','result_too_big','memory_up',
                     'result_refused','cutter_lost','given_up','film_closed')),
                CONSTRAINT health_video_runs_ended_by_check CHECK (ended_by IS NULL OR coalesce(fail_code = 'given_up', false)),
                CONSTRAINT health_video_runs_seconds_check CHECK (seconds > 0)
            );
            CREATE UNIQUE INDEX health_video_runs_one_unfinished_unique ON health_video_runs (video_id)
                WHERE status IN ('waiting','fetching','cutting','checking');
            CREATE UNIQUE INDEX health_video_runs_one_active_unique ON health_video_runs ((true))
                WHERE status IN ('fetching','cutting','checking');
            -- Q: the run that waits longest, and the place in the queue.
            CREATE INDEX health_video_runs_waiting_index ON health_video_runs (created_at, id) WHERE status = 'waiting';
            -- Q: the newest run of a video (also serves the video_id foreign key).
            CREATE INDEX health_video_runs_video_created_index ON health_video_runs (video_id, created_at DESC);
            CREATE INDEX health_video_runs_ended_by_index ON health_video_runs (ended_by);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE health_video_runs, health_video_upload_pieces, health_video_uploads');
    }
};
