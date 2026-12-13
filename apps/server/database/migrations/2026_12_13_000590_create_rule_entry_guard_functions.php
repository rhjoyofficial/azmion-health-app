<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Shared guards for the five rule-data tables of WP-04 (plan-WP-04 decision 6, review item R8):
 * medicine_rules, critical_value_rules, helplines, hospitals, danger_signs.
 *
 * core_rule_entry_guard(kind): a row trigger each of those tables attaches (BEFORE INSERT OR UPDATE OR DELETE),
 * with the rule set kind its rows must belong to as the argument. An entry may be written, changed or removed only
 * while its rule set is a draft (spec/08 section 3.2: published versions are history that records point at), and
 * only inside a rule set of the right kind. Both the old and the new rule set are checked, so an UPDATE cannot move
 * a row out of, or into, a published set. The check makes a no-op UPDATE of the rule set row (WP-03 lesson): a
 * concurrent status change then either waits for this transaction or, at REPEATABLE READ, fails with a serialization
 * error, so a publish that validates the entries never misses one committed beside it.
 *
 * core_rule_sets_kind_guard(): on rule_sets, a draft cannot change its kind while it already holds entries
 * (the entries would then sit in a list of another kind). The entry tables are created later in this WP, so the
 * function looks each one up by name and skips a table that does not exist yet.
 *
 * TRUNCATE of an entry table is refused by each table's own BEFORE TRUNCATE trigger (core_refuse_change()).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION core_rule_entry_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                set_status text;
                set_kind text;
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    SELECT status INTO set_status FROM rule_sets WHERE id = OLD.rule_set_id;
                    IF set_status = 'draft' THEN
                        UPDATE rule_sets SET updated_at = updated_at WHERE id = OLD.rule_set_id
                            RETURNING status INTO set_status;
                    END IF;
                    IF set_status IS DISTINCT FROM 'draft' THEN
                        RAISE EXCEPTION '%: rule set % is %, its entries are frozen', TG_TABLE_NAME, OLD.rule_set_id, set_status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    SELECT status, kind INTO set_status, set_kind FROM rule_sets WHERE id = NEW.rule_set_id;
                    IF NOT FOUND THEN
                        RETURN NEW; -- the foreign key reports a missing rule set
                    END IF;
                    IF set_kind <> TG_ARGV[0] THEN
                        RAISE EXCEPTION '%: rule set % is of kind %, not %', TG_TABLE_NAME, NEW.rule_set_id, set_kind, TG_ARGV[0]
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- Only a draft row can take the no-op update (the rule_sets guard freezes published rows), and the
                    -- status is read again after the row lock, in case it changed while this transaction waited.
                    IF set_status = 'draft' THEN
                        UPDATE rule_sets SET updated_at = updated_at WHERE id = NEW.rule_set_id
                            RETURNING status INTO set_status;
                    END IF;
                    IF set_status <> 'draft' THEN
                        RAISE EXCEPTION '%: rule set % is %, its entries are frozen', TG_TABLE_NAME, NEW.rule_set_id, set_status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                RETURN OLD;
            END;
            $$;

            CREATE OR REPLACE FUNCTION core_rule_sets_kind_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                entry_table text;
                found_entry boolean;
            BEGIN
                IF NEW.kind IS DISTINCT FROM OLD.kind THEN
                    FOREACH entry_table IN ARRAY ARRAY['medicine_rules', 'critical_value_rules', 'helplines', 'hospitals', 'danger_signs'] LOOP
                        IF to_regclass(entry_table) IS NOT NULL THEN
                            EXECUTE format('SELECT EXISTS (SELECT 1 FROM %I WHERE rule_set_id = $1)', entry_table)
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
            $$;

            CREATE TRIGGER rule_sets_kind_guard BEFORE UPDATE OF kind ON rule_sets
                FOR EACH ROW EXECUTE FUNCTION core_rule_sets_kind_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS rule_sets_kind_guard ON rule_sets;
            DROP FUNCTION IF EXISTS core_rule_sets_kind_guard();
            DROP FUNCTION IF EXISTS core_rule_entry_guard();
            SQL);
    }
};
