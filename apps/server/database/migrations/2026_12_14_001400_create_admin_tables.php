<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M11 Admin, the rest after areas (spec/02 section 12, FR-ADM-01, 05, 06, 07, 10, FR-WEB-01 to 03; plan-WP-05
 * group B): recording_requests, quality_reviews, cms_entries, cms_entry_versions, incidents, incident_events
 * (APPEND-ONLY), daily_metrics (PK (day, metric, dimension), no id, no model: written by a job with plain upserts).
 * areas came first with the lead (001200); the settings kit tables are WP-02's.
 *
 * - Every user reference has a FK to users (decision 4): RESTRICT when NOT NULL, SET NULL when nullable, also where
 *   spec/02 names none (cms_entry_versions.edited_by, incidents.investigator_id, incident_events.by_user_id).
 *   One exception, named: recording_requests.approved_by is RESTRICT, because an approved, delivered or closed
 *   request must name its approver (decision 12); a SET NULL there would fail that CHECK with a confusing error.
 * - recording_requests (replay_id, recording_id) -> recording_replays (id, recording_id) (decision 5): the replay is
 *   a copy of the requested recording. New UNIQUE (id, recording_id) on recording_replays (here, not in 001500 as
 *   the plan's file list says: this is the migration that needs it). ON DELETE SET NULL (replay_id): an expired
 *   replay copy is removed by its sweep; the request keeps its recording and its delivery facts.
 * - cms_entries (published_version_id, id) -> cms_entry_versions (id, entry_id) (decision 5): only a version of the
 *   same entry is published. NO ACTION (checked at the end of the statement), so deleting an entry removes it and its
 *   versions in one go (CASCADE), while the published version alone cannot be removed by the retention job.
 * - Decision 12 CHECKs: approved / delivered / closed need approved_by; delivered needs delivered_at and a delivery
 *   method; quality_reviews done needs done_at; incidents closed needs closed_at; cms_entries published needs
 *   published_version_id and published_at.
 * - incident_events: APPEND-ONLY, TRUNCATE included (decision 14); from_status NULL (first event), to_status NOT NULL,
 *   both from the incidents status list. Its parent's CASCADE meets the append-only trigger: an incident with history
 *   cannot be deleted (as for complaints and complaint_events in WP-04).
 * - daily_metrics.value is a signed bigint (decision 16: a metric, not money), so decision 15's ">= 0" does not apply.
 * Departures beyond the plan (each a named CHECK, each tested): recording_requests_closed_check (a closed request says
 * when), quality_reviews_scores_check (scores is a JSON object), cms_entry_versions_version_check (> 0),
 * cms_entry_versions_blocks_check (a JSON list), cms_entry_versions_seo_check (a JSON object),
 * daily_metrics_metric_check (a lower-case key, so a typo cannot open a second series).
 */
return new class extends Migration
{
    private const string INCIDENT_STATUSES = "('reported','investigating','action_taken','closed')";

    public function up(): void
    {
        $incidentStatuses = self::INCIDENT_STATUSES;

        DB::unprepared(<<<SQL
            ALTER TABLE recording_replays
                ADD CONSTRAINT recording_replays_id_recording_unique UNIQUE (id, recording_id);

            CREATE TABLE recording_requests (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                recording_id uuid NOT NULL,
                requested_by uuid NOT NULL,
                requester_kind text NOT NULL,
                reason text NOT NULL,
                status text NOT NULL,
                approved_by uuid NULL,
                decision_reason text NULL,
                delivery_method text NULL,
                replay_id uuid NULL,
                delivered_at timestamptz(6) NULL,
                closed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT recording_requests_recording_id_foreign FOREIGN KEY (recording_id)
                    REFERENCES recordings (id) ON DELETE RESTRICT,
                CONSTRAINT recording_requests_requested_by_foreign FOREIGN KEY (requested_by)
                    REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT recording_requests_approved_by_foreign FOREIGN KEY (approved_by)
                    REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT recording_requests_replay_recording_foreign FOREIGN KEY (replay_id, recording_id)
                    REFERENCES recording_replays (id, recording_id) ON DELETE SET NULL (replay_id),
                CONSTRAINT recording_requests_requester_kind_check CHECK (requester_kind IN ('patient','doctor','authority','internal')),
                CONSTRAINT recording_requests_status_check CHECK (status IN ('requested','approved','rejected','delivered','closed')),
                CONSTRAINT recording_requests_delivery_method_check CHECK (delivery_method IN ('stream_link','secure_copy')),
                CONSTRAINT recording_requests_approver_check CHECK (approved_by IS NULL OR approved_by <> requested_by),
                CONSTRAINT recording_requests_approved_check CHECK (
                    status NOT IN ('approved','delivered','closed') OR approved_by IS NOT NULL),
                CONSTRAINT recording_requests_delivered_check CHECK (
                    status <> 'delivered' OR (delivered_at IS NOT NULL AND delivery_method IS NOT NULL)),
                CONSTRAINT recording_requests_closed_check CHECK (status <> 'closed' OR closed_at IS NOT NULL)
            );
            CREATE INDEX recording_requests_recording_id_index ON recording_requests (recording_id);
            CREATE INDEX recording_requests_requested_by_index ON recording_requests (requested_by);
            CREATE INDEX recording_requests_approved_by_index ON recording_requests (approved_by);
            -- Also serves the (replay_id, recording_id) composite foreign key.
            CREATE INDEX recording_requests_replay_id_index ON recording_requests (replay_id);
            -- Q: admin request queue.
            CREATE INDEX recording_requests_status_created_index ON recording_requests (status, created_at);

            CREATE TABLE quality_reviews (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                consult_id uuid NOT NULL,
                sample_batch text NOT NULL,
                reviewer_id uuid NOT NULL,
                scores jsonb NOT NULL,
                total_score smallint NOT NULL,
                comments_enc text NULL,
                status text NOT NULL,
                done_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the consult_id foreign key.
                CONSTRAINT quality_reviews_consult_reviewer_unique UNIQUE (consult_id, reviewer_id),
                CONSTRAINT quality_reviews_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT quality_reviews_reviewer_id_foreign FOREIGN KEY (reviewer_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT quality_reviews_total_score_check CHECK (total_score BETWEEN 0 AND 100),
                CONSTRAINT quality_reviews_scores_check CHECK (jsonb_typeof(scores) = 'object'),
                CONSTRAINT quality_reviews_status_check CHECK (status IN ('assigned','done')),
                CONSTRAINT quality_reviews_done_check CHECK (status <> 'done' OR done_at IS NOT NULL)
            );
            -- Q: a reviewer's open sample (also serves the reviewer_id foreign key).
            CREATE INDEX quality_reviews_reviewer_status_index ON quality_reviews (reviewer_id, status);

            CREATE TABLE cms_entries (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                kind text NOT NULL,
                slug text NOT NULL,
                locale text NOT NULL,
                is_legal_draft boolean NOT NULL DEFAULT false,
                status text NOT NULL,
                published_version_id uuid NULL,
                published_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT cms_entries_kind_slug_locale_unique UNIQUE (kind, slug, locale),
                CONSTRAINT cms_entries_kind_check CHECK (kind IN ('page','post','legal','faq','service')),
                CONSTRAINT cms_entries_locale_check CHECK (locale IN ('bn','en')),
                CONSTRAINT cms_entries_status_check CHECK (status IN ('draft','published','archived')),
                CONSTRAINT cms_entries_published_check CHECK (
                    status <> 'published' OR (published_version_id IS NOT NULL AND published_at IS NOT NULL))
            );
            -- Q: blog list.
            CREATE INDEX cms_entries_kind_status_published_index ON cms_entries (kind, status, published_at DESC);
            -- Also serves the (published_version_id, id) composite foreign key.
            CREATE INDEX cms_entries_published_version_id_index ON cms_entries (published_version_id);

            CREATE TABLE cms_entry_versions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                entry_id uuid NOT NULL,
                version integer NOT NULL,
                title text NOT NULL,
                summary text NULL,
                blocks jsonb NOT NULL,
                seo jsonb NULL,
                edited_by uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the entry_id foreign key.
                CONSTRAINT cms_entry_versions_entry_version_unique UNIQUE (entry_id, version),
                -- Target of cms_entries (published_version_id, id).
                CONSTRAINT cms_entry_versions_id_entry_unique UNIQUE (id, entry_id),
                CONSTRAINT cms_entry_versions_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES cms_entries (id) ON DELETE CASCADE,
                CONSTRAINT cms_entry_versions_edited_by_foreign FOREIGN KEY (edited_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT cms_entry_versions_version_check CHECK (version > 0),
                CONSTRAINT cms_entry_versions_blocks_check CHECK (jsonb_typeof(blocks) = 'array'),
                CONSTRAINT cms_entry_versions_seo_check CHECK (jsonb_typeof(seo) = 'object')
            );
            CREATE INDEX cms_entry_versions_edited_by_index ON cms_entry_versions (edited_by);

            ALTER TABLE cms_entries
                ADD CONSTRAINT cms_entries_published_version_foreign FOREIGN KEY (published_version_id, id)
                    REFERENCES cms_entry_versions (id, entry_id) ON DELETE NO ACTION;

            CREATE TABLE incidents (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                number text NOT NULL,
                reported_by uuid NOT NULL,
                consult_id uuid NULL,
                person_id uuid NULL,
                severity text NOT NULL,
                category text NOT NULL,
                description_enc text NOT NULL,
                status text NOT NULL,
                investigator_id uuid NULL,
                root_cause_enc text NULL,
                actions_enc text NULL,
                closed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT incidents_number_unique UNIQUE (number),
                CONSTRAINT incidents_reported_by_foreign FOREIGN KEY (reported_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT incidents_consult_id_foreign FOREIGN KEY (consult_id) REFERENCES consults (id) ON DELETE RESTRICT,
                CONSTRAINT incidents_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT incidents_investigator_id_foreign FOREIGN KEY (investigator_id) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT incidents_severity_check CHECK (severity IN ('near_miss','low','moderate','severe','death')),
                CONSTRAINT incidents_status_check CHECK (status IN {$incidentStatuses}),
                CONSTRAINT incidents_closed_check CHECK (status <> 'closed' OR closed_at IS NOT NULL)
            );
            CREATE INDEX incidents_reported_by_index ON incidents (reported_by);
            CREATE INDEX incidents_consult_id_index ON incidents (consult_id);
            CREATE INDEX incidents_person_id_index ON incidents (person_id);
            CREATE INDEX incidents_investigator_id_index ON incidents (investigator_id);
            -- Q: incident board.
            CREATE INDEX incidents_status_severity_index ON incidents (status, severity);

            CREATE TABLE incident_events (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                incident_id uuid NOT NULL,
                from_status text NULL,
                to_status text NOT NULL,
                note_enc text NULL,
                by_user_id uuid NOT NULL,
                at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT incident_events_incident_id_foreign FOREIGN KEY (incident_id) REFERENCES incidents (id) ON DELETE CASCADE,
                CONSTRAINT incident_events_by_user_id_foreign FOREIGN KEY (by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT incident_events_from_status_check CHECK (from_status IN {$incidentStatuses}),
                CONSTRAINT incident_events_to_status_check CHECK (to_status IN {$incidentStatuses})
            );
            -- Q: an incident's timeline (also serves the incident_id foreign key).
            CREATE INDEX incident_events_incident_at_index ON incident_events (incident_id, at);
            CREATE INDEX incident_events_by_user_id_index ON incident_events (by_user_id);
            CREATE TRIGGER incident_events_append_only BEFORE UPDATE OR DELETE ON incident_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER incident_events_no_truncate BEFORE TRUNCATE ON incident_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE daily_metrics (
                day date NOT NULL,
                metric text NOT NULL,
                dimension text NOT NULL DEFAULT '',
                value bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT daily_metrics_pkey PRIMARY KEY (day, metric, dimension),
                CONSTRAINT daily_metrics_metric_check CHECK (metric ~ '^[a-z][a-z0-9_]*$')
            );
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; core_refuse_change() is shared and stays.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS daily_metrics;
            DROP TABLE IF EXISTS incident_events;
            DROP TABLE IF EXISTS incidents;
            ALTER TABLE IF EXISTS cms_entries DROP CONSTRAINT IF EXISTS cms_entries_published_version_foreign;
            DROP TABLE IF EXISTS cms_entry_versions;
            DROP TABLE IF EXISTS cms_entries;
            DROP TABLE IF EXISTS quality_reviews;
            DROP TABLE IF EXISTS recording_requests;
            ALTER TABLE recording_replays DROP CONSTRAINT IF EXISTS recording_replays_id_recording_unique;
            SQL);
    }
};
