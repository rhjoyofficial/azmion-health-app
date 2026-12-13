<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M06 medicine knowledge (spec/02 section 7, FR-RX-03 to 05, FR-ADM-03, DR-19): medicine_import_batches,
 * medicines (trigram search), medicine_interactions, medicine_rules (rule data).
 * - medicine_rules rows are frozen once their rule set leaves draft, and must sit in a rule set of kind
 *   'medicine_rules' (plan-WP-04 decision 6, review item R8): the shared row trigger core_rule_entry_guard() from
 *   2026_12_13_000590, plus a BEFORE TRUNCATE refusal (core_refuse_change()).
 * - medicine_import_batches.source gets the CHECK list spec/02 gives in brackets; imported_by gets FK users
 *   RESTRICT (decision 3).
 * - Departures beyond spec/02, each named: one active import batch at a time ("one import replaces the active
 *   list"); row_count >= 0; a rule's match_type says which of generic_name / medicine_id it carries;
 *   applies_when is a JSON object.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE medicine_import_batches (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                source text NOT NULL,
                file_id uuid NULL,
                row_count integer NOT NULL,
                imported_by uuid NOT NULL,
                status text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT medicine_import_batches_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT medicine_import_batches_imported_by_foreign FOREIGN KEY (imported_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT medicine_import_batches_source_check CHECK (source IN ('sample','dgda','licensed_db')),
                CONSTRAINT medicine_import_batches_status_check CHECK (status IN ('loaded','active','replaced')),
                CONSTRAINT medicine_import_batches_row_count_check CHECK (row_count >= 0)
            );
            CREATE INDEX medicine_import_batches_file_id_index ON medicine_import_batches (file_id);
            CREATE INDEX medicine_import_batches_imported_by_index ON medicine_import_batches (imported_by);
            -- One import replaces the active list: at most one active batch.
            CREATE UNIQUE INDEX medicine_import_batches_one_active_unique ON medicine_import_batches ((true)) WHERE status = 'active';

            CREATE TABLE medicines (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                brand_name text NOT NULL,
                generic_name text NOT NULL,
                strength text NULL,
                form text NOT NULL,
                manufacturer text NULL,
                dar_number text NULL,
                import_batch_id uuid NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                is_sample boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT medicines_import_batch_id_foreign FOREIGN KEY (import_batch_id)
                    REFERENCES medicine_import_batches (id) ON DELETE RESTRICT
            );
            -- Q: medicine search as the doctor types (F9).
            CREATE INDEX medicines_brand_name_trgm_index ON medicines USING gin (brand_name gin_trgm_ops);
            CREATE INDEX medicines_generic_name_trgm_index ON medicines USING gin (generic_name gin_trgm_ops);
            -- Q: rule and interaction lookups.
            CREATE INDEX medicines_generic_name_index ON medicines (generic_name);
            CREATE INDEX medicines_import_batch_id_index ON medicines (import_batch_id);

            CREATE TABLE medicine_interactions (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                generic_a text NOT NULL,
                generic_b text NOT NULL,
                severity text NOT NULL,
                text_en text NOT NULL,
                is_sample boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT medicine_interactions_pair_unique UNIQUE (generic_a, generic_b),
                -- One row per pair.
                CONSTRAINT medicine_interactions_order_check CHECK (generic_a < generic_b),
                CONSTRAINT medicine_interactions_severity_check CHECK (severity IN ('minor','moderate','major'))
            );

            CREATE TABLE medicine_rules (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                rule_set_id uuid NOT NULL,
                match_type text NOT NULL,
                generic_name text NULL,
                medicine_id uuid NULL,
                list_tag text NOT NULL,
                applies_when jsonb NOT NULL DEFAULT '{}',
                on_violation text NOT NULL,
                reason_en text NULL,
                reason_bn text NULL,
                note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                -- Also serves the rule_set_id foreign key.
                CONSTRAINT medicine_rules_entry_unique UNIQUE NULLS NOT DISTINCT (rule_set_id, generic_name, medicine_id, list_tag),
                CONSTRAINT medicine_rules_rule_set_id_foreign FOREIGN KEY (rule_set_id) REFERENCES rule_sets (id) ON DELETE RESTRICT,
                CONSTRAINT medicine_rules_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT,
                CONSTRAINT medicine_rules_match_type_check CHECK (match_type IN ('generic','medicine')),
                CONSTRAINT medicine_rules_target_check CHECK (num_nonnulls(generic_name, medicine_id) = 1),
                CONSTRAINT medicine_rules_match_target_check CHECK ((match_type = 'generic') = (generic_name IS NOT NULL)),
                CONSTRAINT medicine_rules_list_tag_check CHECK (list_tag IN ('O','A','B1','B2','blocked')),
                CONSTRAINT medicine_rules_applies_when_check CHECK (jsonb_typeof(applies_when) = 'object'),
                CONSTRAINT medicine_rules_on_violation_check CHECK (on_violation IN ('allow','warn','refuse')),
                CONSTRAINT medicine_rules_blocked_check CHECK (list_tag <> 'blocked' OR on_violation = 'refuse'),
                CONSTRAINT medicine_rules_reason_check CHECK (on_violation = 'allow' OR reason_en IS NOT NULL)
            );
            CREATE INDEX medicine_rules_medicine_id_index ON medicine_rules (medicine_id);

            -- Rows of a published rule set are history that signed prescriptions pin (decision 6, R8).
            CREATE TRIGGER medicine_rules_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON medicine_rules
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('medicine_rules');
            CREATE TRIGGER medicine_rules_no_truncate BEFORE TRUNCATE ON medicine_rules
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS medicine_rules;
            DROP TABLE IF EXISTS medicine_interactions;
            DROP TABLE IF EXISTS medicines;
            DROP TABLE IF EXISTS medicine_import_batches;
            SQL);
    }
};
