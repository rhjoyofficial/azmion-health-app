<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Settings for the WP-09 editor (plan-WP-09 decisions 3, 5a, 6, 7).
 *
 * - An override can be removed: `setting_changes.action` set | clear | cancel (a clear never on global, and a clear
 *   or a cancel never carries a value); `settings.is_cleared` marks a level that holds nothing now.
 * - A scheduled change can be cancelled, as a fact of its own: `setting_changes.cancels_change_id` names it, once.
 * - The WP-02 money check is REPLACED: it now looks only at a value that is set (a clear or a cancel row carries
 *   JSON null), and it refuses a set of JSON null unless the definition's `allowed` says nullable (brand.logo_file).
 * - `setting_definitions.step_up_class` (none, money, role, brand, spec), held to needs_step_up.
 * - A scope target must exist and is locked by a no-op UPDATE (CLAUDE.md: a lock-only guard fails at REPEATABLE
 *   READ); an area or a role that a setting, a change or (areas) a scoped grant names is never deleted.
 */
return new class extends Migration
{
    /** The WP-02 body of core_settings_money_check(), put back by down(). */
    private const string MONEY_CHECK_WP02 = <<<'SQL'
        CREATE OR REPLACE FUNCTION core_settings_money_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            setting_type text;
            v jsonb := to_jsonb(NEW) -> TG_ARGV[0];
        BEGIN
            SELECT type INTO setting_type FROM setting_definitions WHERE key = NEW.key;
            IF setting_type IN ('money_taka', 'bp') THEN
                IF jsonb_typeof(v) <> 'number'
                    OR v::numeric <> trunc(v::numeric)
                    OR v::numeric < 0
                    OR (setting_type = 'bp' AND v::numeric > 10000) THEN
                    RAISE EXCEPTION 'setting %: % value % refused (whole number, at least 0, bp at most 10000)',
                        NEW.key, setting_type, v USING ERRCODE = 'check_violation';
                END IF;
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE setting_changes
                ADD COLUMN action text NOT NULL DEFAULT 'set',
                ADD COLUMN cancels_change_id uuid NULL,
                ADD CONSTRAINT setting_changes_action_check CHECK (action IN ('set', 'clear', 'cancel')),
                -- Global has no parent: "back to the default" on global is a set of the default value.
                ADD CONSTRAINT setting_changes_clear_scope_check CHECK (action <> 'clear' OR scope_type <> 'global'),
                -- A clear or a cancel never carries a value (a set of JSON null is the nullable brand.logo_file).
                ADD CONSTRAINT setting_changes_value_action_check CHECK (action = 'set' OR new_value = 'null'::jsonb),
                ADD CONSTRAINT setting_changes_cancel_pair_check CHECK ((action = 'cancel') = (cancels_change_id IS NOT NULL)),
                ADD CONSTRAINT setting_changes_cancels_change_id_foreign FOREIGN KEY (cancels_change_id)
                    REFERENCES setting_changes (id) ON DELETE RESTRICT;

            -- One cancel per change.
            CREATE UNIQUE INDEX setting_changes_one_cancel_unique ON setting_changes (cancels_change_id)
                WHERE cancels_change_id IS NOT NULL;
            -- Q: the delete guards of areas and roles ask "does any setting name this target".
            CREATE INDEX setting_changes_scope_target_index ON setting_changes (scope_type, scope_id) WHERE scope_id IS NOT NULL;
            CREATE INDEX settings_scope_target_index ON settings (scope_type, scope_id) WHERE scope_id IS NOT NULL;

            ALTER TABLE settings ADD COLUMN is_cleared boolean NOT NULL DEFAULT false;

            -- A cancel names a change of the same key and scope that is a set or a clear and has not started.
            CREATE OR REPLACE FUNCTION setting_changes_cancel_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                target setting_changes%ROWTYPE;
            BEGIN
                IF NEW.action <> 'cancel' OR NEW.cancels_change_id IS NULL THEN
                    RETURN NEW; -- setting_changes_cancel_pair_check speaks for a half pair
                END IF;
                SELECT * INTO target FROM setting_changes WHERE id = NEW.cancels_change_id;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'setting_changes_cancel_guard: change % does not exist', NEW.cancels_change_id
                        USING ERRCODE = 'foreign_key_violation';
                END IF;
                IF target.key <> NEW.key OR target.scope_type <> NEW.scope_type
                    OR target.scope_id IS DISTINCT FROM NEW.scope_id THEN
                    RAISE EXCEPTION 'setting_changes_cancel_guard: change % is for another key or scope', target.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF target.action NOT IN ('set', 'clear') THEN
                    RAISE EXCEPTION 'setting_changes_cancel_guard: change % is a cancel; a cancel is never cancelled', target.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF target.effective_from <= NEW.changed_at THEN
                    RAISE EXCEPTION 'setting_changes_cancel_guard: change % has started (effective %); change it with a new set',
                        target.id, target.effective_from USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER setting_changes_cancel_guard BEFORE INSERT ON setting_changes
                FOR EACH ROW EXECUTE FUNCTION setting_changes_cancel_guard();

            -- REPLACED (WP-02): only a value that is set is checked (a clear or a cancel row carries JSON null), and a
            -- set of JSON null needs a nullable definition. Money and bp values: whole numbers, never negative, bp at
            -- most 10000, as before. TG_ARGV[0] names the value column of the table.
            CREATE OR REPLACE FUNCTION core_settings_money_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                setting_type text;
                setting_allowed jsonb;
                v jsonb := to_jsonb(NEW) -> TG_ARGV[0];
                row_action text := to_jsonb(NEW) ->> 'action';
            BEGIN
                IF row_action IS NOT NULL AND row_action <> 'set' THEN
                    RETURN NEW;
                END IF;
                SELECT type, allowed INTO setting_type, setting_allowed FROM setting_definitions WHERE key = NEW.key;
                IF setting_type IN ('money_taka', 'bp') THEN
                    IF jsonb_typeof(v) <> 'number'
                        OR v::numeric <> trunc(v::numeric)
                        OR v::numeric < 0
                        OR (setting_type = 'bp' AND v::numeric > 10000) THEN
                        RAISE EXCEPTION 'setting %: % value % refused (whole number, at least 0, bp at most 10000)',
                            NEW.key, setting_type, v USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF v = 'null'::jsonb AND (setting_allowed -> 'nullable') IS DISTINCT FROM 'true'::jsonb THEN
                    RAISE EXCEPTION 'setting %: JSON null refused (the definition is not nullable)', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            -- The target of a scoped row exists for its scope type, and is held by a no-op UPDATE until this
            -- transaction ends, so a delete of the target waits (and its guard then sees this row).
            CREATE OR REPLACE FUNCTION settings_scope_target_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                found_id uuid;
            BEGIN
                IF NEW.scope_type = 'global' THEN
                    RETURN NEW;
                END IF;
                IF NEW.scope_type = 'area' THEN
                    UPDATE areas SET updated_at = updated_at
                     WHERE id = NEW.scope_id AND level IN ('division', 'district', 'upazila') RETURNING id INTO found_id;
                ELSIF NEW.scope_type = 'speciality' THEN
                    UPDATE specialities SET updated_at = updated_at WHERE id = NEW.scope_id RETURNING id INTO found_id;
                ELSIF NEW.scope_type = 'doctor' THEN
                    UPDATE doctors SET updated_at = updated_at WHERE id = NEW.scope_id RETURNING id INTO found_id;
                ELSIF NEW.scope_type = 'role' THEN
                    UPDATE roles SET updated_at = updated_at WHERE id = NEW.scope_id RETURNING id INTO found_id;
                END IF;
                IF found_id IS NULL THEN
                    RAISE EXCEPTION 'settings_scope_target_guard: % % does not exist (an area must be a division, district or upazila)',
                        NEW.scope_type, NEW.scope_id USING ERRCODE = 'foreign_key_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER settings_scope_target_guard BEFORE INSERT OR UPDATE OF scope_type, scope_id ON settings
                FOR EACH ROW EXECUTE FUNCTION settings_scope_target_guard();
            CREATE TRIGGER setting_changes_scope_target_guard BEFORE INSERT ON setting_changes
                FOR EACH ROW EXECUTE FUNCTION settings_scope_target_guard();

            -- An area or a role that a setting names is never deleted (the scoped rows have no FK: polymorphic).
            CREATE OR REPLACE FUNCTION settings_scope_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM settings WHERE scope_type = TG_ARGV[0] AND scope_id = OLD.id)
                    OR EXISTS (SELECT 1 FROM setting_changes WHERE scope_type = TG_ARGV[0] AND scope_id = OLD.id)
                    OR (TG_ARGV[0] = 'area' AND EXISTS (SELECT 1 FROM user_roles WHERE scope_type = 'area' AND scope_id = OLD.id)) THEN
                    RAISE EXCEPTION '%_setting_scope_delete_guard: % % is in use by a setting or a scoped grant', TG_TABLE_NAME, TG_ARGV[0], OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;

            CREATE TRIGGER areas_setting_scope_delete_guard BEFORE DELETE ON areas
                FOR EACH ROW EXECUTE FUNCTION settings_scope_delete_guard('area');
            CREATE TRIGGER roles_setting_scope_delete_guard BEFORE DELETE ON roles
                FOR EACH ROW EXECUTE FUNCTION settings_scope_delete_guard('role');

            ALTER TABLE setting_definitions ADD COLUMN step_up_class text NOT NULL DEFAULT 'none';
            SQL);

        // Existing rows take their class (and their step-up flag, which the class decides) from the catalogue file; a
        // fresh database has no rows yet, and SettingDefinitionSeeder writes both from now on.
        foreach (require database_path('data/settings-catalogue.php') as $row) {
            DB::table('setting_definitions')->where('key', $row['key'])->update([
                'step_up_class' => $row['step_up_class'],
                'needs_step_up' => $row['step_up'],
            ]);
        }

        DB::unprepared(<<<'SQL'
            UPDATE setting_definitions SET step_up_class = 'role' WHERE needs_step_up AND step_up_class = 'none';
            ALTER TABLE setting_definitions
                ADD CONSTRAINT setting_definitions_step_up_class_check CHECK (step_up_class IN ('none', 'money', 'role', 'brand', 'spec')),
                ADD CONSTRAINT setting_definitions_step_up_pair_check CHECK (needs_step_up = (step_up_class <> 'none'));
            SQL);
    }

    public function down(): void
    {
        // setting_changes is append-only and no sample part writes it, so nothing but a rebuild removes such a row.
        if (DB::table('setting_changes')->where('action', '<>', 'set')->exists()) {
            throw new RuntimeException('setting_changes holds clear or cancel rows, which WP-02 would read as a set of JSON null, and the table is append-only: rebuild a local database with `php artisan migrate:fresh --seed` instead.');
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE setting_definitions
                DROP CONSTRAINT setting_definitions_step_up_pair_check,
                DROP CONSTRAINT setting_definitions_step_up_class_check,
                DROP COLUMN step_up_class;

            DROP TRIGGER IF EXISTS roles_setting_scope_delete_guard ON roles;
            DROP TRIGGER IF EXISTS areas_setting_scope_delete_guard ON areas;
            DROP FUNCTION IF EXISTS settings_scope_delete_guard();
            DROP TRIGGER IF EXISTS setting_changes_scope_target_guard ON setting_changes;
            DROP TRIGGER IF EXISTS settings_scope_target_guard ON settings;
            DROP FUNCTION IF EXISTS settings_scope_target_guard();
            DROP TRIGGER IF EXISTS setting_changes_cancel_guard ON setting_changes;
            DROP FUNCTION IF EXISTS setting_changes_cancel_guard();

            ALTER TABLE settings DROP COLUMN is_cleared;
            DROP INDEX IF EXISTS settings_scope_target_index;
            DROP INDEX IF EXISTS setting_changes_scope_target_index;
            DROP INDEX IF EXISTS setting_changes_one_cancel_unique;
            ALTER TABLE setting_changes
                DROP CONSTRAINT setting_changes_cancels_change_id_foreign,
                DROP CONSTRAINT setting_changes_cancel_pair_check,
                DROP CONSTRAINT setting_changes_value_action_check,
                DROP CONSTRAINT setting_changes_clear_scope_check,
                DROP CONSTRAINT setting_changes_action_check,
                DROP COLUMN cancels_change_id,
                DROP COLUMN action;
            SQL);

        DB::unprepared(self::MONEY_CHECK_WP02);
    }
};
