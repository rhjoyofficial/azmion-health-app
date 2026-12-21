<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Rule sets for the WP-09 editor (plan-WP-09 decisions 16 and 17).
 *
 * - core_rule_sets_guard() is REPLACED (WP-02): it lets exactly one more thing through, a true no-op UPDATE of an
 *   ACTIVE row, so the alert guard below can lock the set it reads. A retired row still takes no UPDATE at all.
 * - rule_sets_unreviewed_check: a draft or an in-review version never carries a review or a publish.
 * - rule_sets_publish_guard: a version goes active only with at least one entry, and helplines only with the
 *   national 999 row (read after the set's row lock; entries are written only into a draft).
 * - rule_sets_insert_guard: a new version is a draft, nothing else (an inserted active set would be empty).
 * - critical_alerts_rule_active_guard: an alert only for a rule of the ACTIVE set, read after a no-op UPDATE of
 *   that set's row, so an alert and the publish that retires the set serialise.
 */
return new class extends Migration
{
    /** The WP-02 body of core_rule_sets_guard(), put back by down(). */
    private const string GUARD_WP02 = <<<'SQL'
        CREATE OR REPLACE FUNCTION core_rule_sets_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF OLD.status <> 'draft' THEN
                    RAISE EXCEPTION 'rule set %: a % version is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END IF;

            IF OLD.status = 'retired'
                OR (OLD.status = 'active'
                    AND (NEW.status <> 'retired'
                        OR (to_jsonb(NEW) - 'status' - 'updated_at') <> (to_jsonb(OLD) - 'status' - 'updated_at'))) THEN
                RAISE EXCEPTION 'rule set %: a published version is frozen (only active to retired is allowed)', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- REPLACED (WP-02): one more thing passes, a true no-op on an ACTIVE row (the alert guard's lock).
            CREATE OR REPLACE FUNCTION core_rule_sets_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN
                        RAISE EXCEPTION 'rule set %: a % version is never deleted', OLD.id, OLD.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status = 'active' AND to_jsonb(NEW) = to_jsonb(OLD) THEN
                    RETURN NEW;
                END IF;

                IF OLD.status = 'retired'
                    OR (OLD.status = 'active'
                        AND (NEW.status <> 'retired'
                            OR (to_jsonb(NEW) - 'status' - 'updated_at') <> (to_jsonb(OLD) - 'status' - 'updated_at'))) THEN
                    RAISE EXCEPTION 'rule set %: a published version is frozen (only active to retired is allowed)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            ALTER TABLE rule_sets ADD CONSTRAINT rule_sets_unreviewed_check CHECK (
                status NOT IN ('draft', 'in_review')
                OR (reviewed_by IS NULL AND published_by IS NULL AND published_at IS NULL));

            -- A version goes active only with entries; helplines only with the national 999 row. Runs inside the
            -- UPDATE, so after the set's row lock; entries change only while the set is a draft.
            CREATE OR REPLACE FUNCTION rule_sets_publish_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                has_entries boolean;
            BEGIN
                has_entries := CASE NEW.kind
                    WHEN 'medicine_rules' THEN EXISTS (SELECT 1 FROM medicine_rules WHERE rule_set_id = NEW.id)
                    WHEN 'danger_signs' THEN EXISTS (SELECT 1 FROM danger_signs WHERE rule_set_id = NEW.id)
                    WHEN 'critical_values' THEN EXISTS (SELECT 1 FROM critical_value_rules WHERE rule_set_id = NEW.id)
                    WHEN 'helplines' THEN EXISTS (SELECT 1 FROM helplines WHERE rule_set_id = NEW.id)
                    WHEN 'hospitals' THEN EXISTS (SELECT 1 FROM hospitals WHERE rule_set_id = NEW.id)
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
            $$;

            CREATE TRIGGER rule_sets_publish_guard BEFORE UPDATE OF status ON rule_sets
                FOR EACH ROW WHEN (NEW.status = 'active' AND OLD.status <> 'active')
                EXECUTE FUNCTION rule_sets_publish_guard();

            CREATE OR REPLACE FUNCTION rule_sets_insert_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status <> 'draft' THEN
                    RAISE EXCEPTION 'rule_sets_insert_guard: a new rule set is a draft, not %', NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER rule_sets_insert_guard BEFORE INSERT ON rule_sets
                FOR EACH ROW EXECUTE FUNCTION rule_sets_insert_guard();

            -- The no-op UPDATE is limited to an active row, so after waiting behind a publish that retired the set
            -- (READ COMMITTED) it finds no row and the alert is refused here; at REPEATABLE READ it gets 40001.
            CREATE OR REPLACE FUNCTION critical_alerts_rule_active_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                set_id uuid;
                locked_id uuid;
            BEGIN
                SELECT rule_set_id INTO set_id FROM critical_value_rules WHERE id = NEW.rule_id;
                IF NOT FOUND THEN
                    RETURN NEW; -- the foreign key reports a missing rule
                END IF;
                UPDATE rule_sets SET updated_at = updated_at WHERE id = set_id AND status = 'active'
                    RETURNING id INTO locked_id;
                IF locked_id IS NULL THEN
                    RAISE EXCEPTION 'critical_alerts_rule_active_guard: rule % belongs to rule set %, which is not active', NEW.rule_id, set_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER critical_alerts_rule_active_guard BEFORE INSERT OR UPDATE OF rule_id ON critical_alerts
                FOR EACH ROW EXECUTE FUNCTION critical_alerts_rule_active_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS critical_alerts_rule_active_guard ON critical_alerts;
            DROP FUNCTION IF EXISTS critical_alerts_rule_active_guard();
            DROP TRIGGER IF EXISTS rule_sets_insert_guard ON rule_sets;
            DROP FUNCTION IF EXISTS rule_sets_insert_guard();
            DROP TRIGGER IF EXISTS rule_sets_publish_guard ON rule_sets;
            DROP FUNCTION IF EXISTS rule_sets_publish_guard();
            ALTER TABLE rule_sets DROP CONSTRAINT IF EXISTS rule_sets_unreviewed_check;
            SQL);

        DB::unprepared(self::GUARD_WP02);
    }
};
