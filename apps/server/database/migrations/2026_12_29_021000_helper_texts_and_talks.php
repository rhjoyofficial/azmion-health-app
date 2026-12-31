<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * What the patient helper stands on (plan-WP-21 "Database first", 021000; decisions 1, 3, 7, 11, 14, 15 and 24).
 *
 * - Two more kinds of versioned rule data: helper_topics and medicine_explanations. They go the same way as the danger signs: draft,
 *   second person, published, frozen. So the two guards that know every kind by name (empty versions, a kind that changes) learn them.
 * - ai_chat_messages: the key of one press, which approved text was shown, more reasons to refuse.
 * - A line is deleted only through a door: the transaction names this one talk, and the talk is closed, quiet and under no legal hold.
 *   30 days and one year are the lower limits of the two settings, so that a wrong setting cannot delete more.
 * - Each line moves the time of its talk, and a closed talk takes none; the update of the talk's row also makes a line wait for its end.
 * - One open talk for a login and a person; one living case at a doctor for a talk.
 *
 * No Action wrote talks before, so up() meets none.
 */
return new class extends Migration
{
    private const string OLD_KINDS = "'medicine_rules','danger_signs','critical_values','helplines','hospitals'";

    private const string NEW_KINDS = self::OLD_KINDS.",'helper_topics','medicine_explanations'";

    private const string OLD_TABLES = "'medicine_rules', 'critical_value_rules', 'helplines', 'hospitals', 'danger_signs'";

    private const string NEW_TABLES = self::OLD_TABLES.", 'helper_topics', 'medicine_explanations'";

    private const string NEW_ENTRIES = <<<'SQL'

                    WHEN 'helper_topics' THEN EXISTS (SELECT 1 FROM helper_topics WHERE rule_set_id = NEW.id)
                    WHEN 'medicine_explanations' THEN EXISTS (SELECT 1 FROM medicine_explanations WHERE rule_set_id = NEW.id)
        SQL;

    public function up(): void
    {
        $this->kinds(self::NEW_KINDS, self::NEW_TABLES, self::NEW_ENTRIES);

        DB::unprepared(<<<'SQL'
            CREATE TABLE helper_topics (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                rule_set_id uuid NOT NULL,
                code text NOT NULL,
                title_bn text NOT NULL,
                title_en text NOT NULL,
                body_bn text NOT NULL,
                body_en text NOT NULL,
                phrases_bn text[] NOT NULL DEFAULT '{}',
                phrases_en text[] NOT NULL DEFAULT '{}',
                speciality_id uuid NULL,
                source text NOT NULL,
                sort smallint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT helper_topics_rule_set_id_foreign FOREIGN KEY (rule_set_id) REFERENCES rule_sets (id) ON DELETE RESTRICT,
                CONSTRAINT helper_topics_speciality_id_foreign FOREIGN KEY (speciality_id) REFERENCES specialities (id) ON DELETE RESTRICT,
                -- Also serves the rule_set_id foreign key.
                CONSTRAINT helper_topics_rule_set_code_unique UNIQUE (rule_set_id, code),
                CONSTRAINT helper_topics_code_check CHECK (code ~ '^[a-z0-9_]{1,60}$'),
                CONSTRAINT helper_topics_texts_check CHECK (
                    title_bn ~ '[^[:space:]]' AND title_en ~ '[^[:space:]]' AND body_bn ~ '[^[:space:]]' AND body_en ~ '[^[:space:]]'),
                CONSTRAINT helper_topics_phrases_check CHECK (cardinality(phrases_bn) + cardinality(phrases_en) > 0),
                CONSTRAINT helper_topics_source_check CHECK (source ~ '[^[:space:]]')
            );
            CREATE INDEX helper_topics_speciality_id_index ON helper_topics (speciality_id);
            CREATE TRIGGER helper_topics_rule_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON helper_topics
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('helper_topics');
            CREATE TRIGGER helper_topics_no_truncate BEFORE TRUNCATE ON helper_topics
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE medicine_explanations (
                id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
                rule_set_id uuid NOT NULL,
                ingredient_id uuid NOT NULL,
                used_for_bn text NOT NULL,
                used_for_en text NOT NULL,
                cautions_bn text NOT NULL,
                cautions_en text NOT NULL,
                source text NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT medicine_explanations_rule_set_id_foreign FOREIGN KEY (rule_set_id) REFERENCES rule_sets (id) ON DELETE RESTRICT,
                CONSTRAINT medicine_explanations_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT,
                -- Also serves the rule_set_id foreign key.
                CONSTRAINT medicine_explanations_rule_set_ingredient_unique UNIQUE (rule_set_id, ingredient_id),
                CONSTRAINT medicine_explanations_texts_check CHECK (
                    used_for_bn ~ '[^[:space:]]' AND used_for_en ~ '[^[:space:]]' AND cautions_bn ~ '[^[:space:]]' AND cautions_en ~ '[^[:space:]]'),
                CONSTRAINT medicine_explanations_source_check CHECK (source ~ '[^[:space:]]')
            );
            CREATE INDEX medicine_explanations_ingredient_id_index ON medicine_explanations (ingredient_id);
            CREATE TRIGGER medicine_explanations_rule_entry_guard BEFORE INSERT OR UPDATE OR DELETE ON medicine_explanations
                FOR EACH ROW EXECUTE FUNCTION core_rule_entry_guard('medicine_explanations');
            CREATE TRIGGER medicine_explanations_no_truncate BEFORE TRUNCATE ON medicine_explanations
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            ALTER TABLE ai_chat_messages
                ADD COLUMN client_key uuid NULL,
                ADD COLUMN source_type text NULL,
                ADD COLUMN source_id uuid NULL,
                ADD COLUMN prescription_item_id uuid NULL,
                ADD CONSTRAINT ai_chat_messages_prescription_item_id_foreign FOREIGN KEY (prescription_item_id) REFERENCES prescription_items (id) ON DELETE RESTRICT,
                -- The text about a medicine is shown through the right to its prescription, so the line has to name it.
                ADD CONSTRAINT ai_chat_messages_medicine_check CHECK (source_type <> 'medicine_explanation' OR prescription_item_id IS NOT NULL),
                ADD CONSTRAINT ai_chat_messages_source_check CHECK ((source_type IS NULL) = (source_id IS NULL)),
                ADD CONSTRAINT ai_chat_messages_source_type_check CHECK (source_type IN ('helper_topic','medicine_explanation','speciality')),
                DROP CONSTRAINT ai_chat_messages_refusal_reason_check,
                ADD CONSTRAINT ai_chat_messages_refusal_reason_check CHECK (refusal_reason IN ('switch_off','dose_change','diagnosis_request',
                    'out_of_scope','not_own_medicine','better_doctor','no_approved_text','unsafe_reply'));
            CREATE INDEX ai_chat_messages_prescription_item_id_index ON ai_chat_messages (prescription_item_id);
            CREATE UNIQUE INDEX ai_chat_messages_client_key_unique ON ai_chat_messages (session_id, client_key) WHERE client_key IS NOT NULL;

            -- Q: my open talk about this person.
            CREATE UNIQUE INDEX ai_chat_sessions_one_open_unique ON ai_chat_sessions (user_id, person_id) WHERE closed_at IS NULL;
            -- Q: talks that are too old, danger apart.
            CREATE INDEX ai_chat_sessions_retention_index ON ai_chat_sessions (highest_triage, last_message_at);
            CREATE UNIQUE INDEX doctor_chats_one_live_per_talk_unique ON doctor_chats (ai_chat_session_id)
                WHERE ai_chat_session_id IS NOT NULL AND status IN ('awaiting_payment','waiting','assigned');

            CREATE OR REPLACE FUNCTION ai_chat_messages_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.ai_chat_retention', true), '') = OLD.session_id::text
                    AND EXISTS (SELECT 1 FROM ai_chat_sessions s WHERE s.id = OLD.session_id AND s.closed_at IS NOT NULL
                        AND s.last_message_at < now() - CASE s.highest_triage WHEN 'danger' THEN interval '1 year' ELSE interval '30 days' END
                        AND (s.legal_hold_until IS NULL OR s.legal_hold_until < now())) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table ai_chat_messages: % refused', TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER ai_chat_messages_append_only ON ai_chat_messages;
            CREATE TRIGGER ai_chat_messages_append_only BEFORE UPDATE OR DELETE ON ai_chat_messages
                FOR EACH ROW EXECUTE FUNCTION ai_chat_messages_guard();

            CREATE OR REPLACE FUNCTION ai_chat_messages_open_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE ai_chat_sessions SET last_message_at = greatest(last_message_at, NEW.sent_at)
                    WHERE id = NEW.session_id AND closed_at IS NULL;
                IF NOT FOUND AND EXISTS (SELECT 1 FROM ai_chat_sessions WHERE id = NEW.session_id) THEN
                    RAISE EXCEPTION 'ai_chat_messages: talk % is closed', NEW.session_id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW; -- the foreign key reports a missing talk
            END;
            $$;
            CREATE TRIGGER ai_chat_messages_open BEFORE INSERT ON ai_chat_messages
                FOR EACH ROW EXECUTE FUNCTION ai_chat_messages_open_guard();
            SQL);
    }

    public function down(): void
    {
        if (DB::table('ai_chat_sessions')->exists() || DB::table('rule_sets')->whereIn('kind', ['helper_topics', 'medicine_explanations'])->exists()) {
            throw new RuntimeException('2026_12_29_021000 does not go back: talks or approved texts stand there and would be lost. On a local database run sample:reset first.');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER ai_chat_messages_open ON ai_chat_messages;
            DROP FUNCTION ai_chat_messages_open_guard();
            DROP TRIGGER ai_chat_messages_append_only ON ai_chat_messages;
            DROP FUNCTION ai_chat_messages_guard();
            CREATE TRIGGER ai_chat_messages_append_only BEFORE UPDATE OR DELETE ON ai_chat_messages
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();

            DROP INDEX doctor_chats_one_live_per_talk_unique;
            DROP INDEX ai_chat_sessions_retention_index;
            DROP INDEX ai_chat_sessions_one_open_unique;
            DROP INDEX ai_chat_messages_client_key_unique;
            ALTER TABLE ai_chat_messages
                DROP CONSTRAINT ai_chat_messages_refusal_reason_check,
                ADD CONSTRAINT ai_chat_messages_refusal_reason_check CHECK (refusal_reason IN ('switch_off','dose_change','diagnosis_request','out_of_scope')),
                DROP CONSTRAINT ai_chat_messages_source_type_check,
                DROP CONSTRAINT ai_chat_messages_source_check,
                DROP COLUMN prescription_item_id,
                DROP COLUMN source_id,
                DROP COLUMN source_type,
                DROP COLUMN client_key;

            DROP TABLE medicine_explanations;
            DROP TABLE helper_topics;
            SQL);

        $this->kinds(self::OLD_KINDS, self::OLD_TABLES, '');
    }

    /**
     * The kinds of rule data, in the three places that know them by name (000600, 000590 and 009010).
     *
     * @param  literal-string  $kinds
     * @param  literal-string  $tables
     * @param  literal-string  $entries
     */
    private function kinds(string $kinds, string $tables, string $entries): void
    {
        DB::unprepared(<<<SQL
            ALTER TABLE rule_sets DROP CONSTRAINT rule_sets_kind_check, ADD CONSTRAINT rule_sets_kind_check CHECK (kind IN ({$kinds}));

            CREATE OR REPLACE FUNCTION core_rule_sets_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                entry_table text;
                found_entry boolean;
            BEGIN
                IF NEW.kind IS DISTINCT FROM OLD.kind THEN
                    FOREACH entry_table IN ARRAY ARRAY[{$tables}] LOOP
                        IF to_regclass(entry_table) IS NOT NULL THEN
                            EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I WHERE rule_set_id = \$1)', entry_table)
                                INTO found_entry USING OLD.id;
                            IF found_entry THEN
                                RAISE EXCEPTION 'rule set %: kind cannot change while % holds its entries', OLD.id, entry_table
                                    USING ERRCODE = 'restrict_violation';
                            END IF;
                        END IF;
                    END LOOP;
                END IF;
                RETURN NEW;
            END;
            \$\$;

            CREATE OR REPLACE FUNCTION rule_sets_publish_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                has_entries boolean;
            BEGIN
                has_entries := CASE NEW.kind
                    WHEN 'medicine_rules' THEN EXISTS (SELECT 1 FROM medicine_rules WHERE rule_set_id = NEW.id)
                    WHEN 'danger_signs' THEN EXISTS (SELECT 1 FROM danger_signs WHERE rule_set_id = NEW.id)
                    WHEN 'critical_values' THEN EXISTS (SELECT 1 FROM critical_value_rules WHERE rule_set_id = NEW.id)
                    WHEN 'helplines' THEN EXISTS (SELECT 1 FROM helplines WHERE rule_set_id = NEW.id)
                    WHEN 'hospitals' THEN EXISTS (SELECT 1 FROM hospitals WHERE rule_set_id = NEW.id){$entries}
                END;
                IF NOT coalesce(has_entries, false) THEN
                    RAISE EXCEPTION 'rule_sets_publish_guard: rule set % (%) has no entries; an empty list is never published', NEW.id, NEW.kind
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.kind = 'helplines' AND NOT EXISTS (
                    SELECT 1 FROM helplines WHERE rule_set_id = NEW.id AND scope = 'national' AND number = '999') THEN
                    RAISE EXCEPTION 'rule_sets_publish_guard: helplines % have no national 999 row', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }
};
