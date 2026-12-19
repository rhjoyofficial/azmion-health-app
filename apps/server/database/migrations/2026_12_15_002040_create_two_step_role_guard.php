<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The two-step backstop (plan-WP-07 decision 19, R17; beyond spec/02, CR list). CR-05: only patients, family adults,
 * doctors and duty doctors may turn two-step sign-in off. The admin may narrow that list (two_step.roles_may_disable,
 * checked by the DisableTwoStep Action with SettingsService); the database holds the ceiling, fixed here in SQL
 * because CR-05 fixes it:
 *
 * - foundation_two_step_role_check: a DEFERRABLE INITIALLY DEFERRED constraint trigger on user_two_factor and
 *   user_roles refuses at COMMIT a login whose second step is off (enabled = false) while it holds an active role
 *   outside PAT, FAD, DOC, DUT, or holds no active role at all (R17: no role counts as "may not disable").
 * - foundation_lock_user_row: a BEFORE trigger on both tables first takes the user row lock with a no-op UPDATE of
 *   users (CLAUDE.md: a lock-only guard fails at REPEATABLE READ), so a disable and a role grant on the same login
 *   serialise. Named a_user_lock_* so it fires before every other BEFORE trigger (PostgreSQL fires them by name).
 * - Rows never move to another login (UPDATE OF user_id is refused; the role kind guard still speaks first).
 * - roles.code and roles.is_system of a system role never change (the guard and the settings read the codes).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION foundation_lock_user_row() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    UPDATE users SET id = id WHERE id = OLD.user_id;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' AND NEW.user_id IS DISTINCT FROM OLD.user_id THEN
                    UPDATE users SET id = id WHERE id = OLD.user_id;
                END IF;
                UPDATE users SET id = id WHERE id = NEW.user_id;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION foundation_two_step_role_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                ids uuid[] := '{}';
                uid uuid;
            BEGIN
                -- The login the row belongs to now, and the one it belonged to (a refused move never gets here).
                IF TG_OP IN ('INSERT', 'UPDATE') THEN
                    ids := array_append(ids, NEW.user_id);
                END IF;
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    ids := array_append(ids, OLD.user_id);
                END IF;
                FOR uid IN SELECT DISTINCT u FROM unnest(ids) AS v (u) WHERE u IS NOT NULL
                LOOP
                    IF EXISTS (SELECT 1 FROM user_two_factor t WHERE t.user_id = uid AND NOT t.enabled)
                       AND (
                           NOT EXISTS (SELECT 1 FROM user_roles ur WHERE ur.user_id = uid AND ur.revoked_at IS NULL)
                           OR EXISTS (
                               SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                               WHERE ur.user_id = uid AND ur.revoked_at IS NULL
                                 AND r.code NOT IN ('PAT','FAD','DOC','DUT')
                           )
                       )
                    THEN
                        RAISE EXCEPTION 'two_step_required_by_role: user % has two-step sign-in off but holds a role outside PAT, FAD, DOC, DUT, or no active role (CR-05)', uid
                            USING ERRCODE = 'check_violation';
                    END IF;
                END LOOP;
                RETURN NULL;
            END;
            $$;

            CREATE OR REPLACE FUNCTION foundation_refuse_user_move() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.user_id IS DISTINCT FROM OLD.user_id THEN
                    RAISE EXCEPTION '% rows never move to another login', TG_TABLE_NAME USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION roles_system_code_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.is_system AND (NEW.code IS DISTINCT FROM OLD.code OR NEW.is_system IS DISTINCT FROM OLD.is_system) THEN
                    RAISE EXCEPTION 'system role codes never change (role %)', OLD.code USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            -- user_two_factor
            CREATE TRIGGER a_user_lock_user_two_factor BEFORE INSERT OR UPDATE OF enabled, user_id OR DELETE ON user_two_factor
                FOR EACH ROW EXECUTE FUNCTION foundation_lock_user_row();
            CREATE TRIGGER user_two_factor_no_move BEFORE UPDATE OF user_id ON user_two_factor
                FOR EACH ROW EXECUTE FUNCTION foundation_refuse_user_move();
            CREATE CONSTRAINT TRIGGER user_two_factor_two_step_role_guard
                AFTER INSERT OR UPDATE OF enabled, user_id ON user_two_factor
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION foundation_two_step_role_check();

            -- user_roles (user_roles_kind_guard of WP-03 sorts between the lock and the move refusal)
            CREATE TRIGGER a_user_lock_user_roles BEFORE INSERT OR UPDATE OF revoked_at, role_id, user_id OR DELETE ON user_roles
                FOR EACH ROW EXECUTE FUNCTION foundation_lock_user_row();
            CREATE TRIGGER user_roles_no_move BEFORE UPDATE OF user_id ON user_roles
                FOR EACH ROW EXECUTE FUNCTION foundation_refuse_user_move();
            CREATE CONSTRAINT TRIGGER user_roles_two_step_role_guard
                AFTER INSERT OR UPDATE OF revoked_at, role_id, user_id OR DELETE ON user_roles
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION foundation_two_step_role_check();

            CREATE TRIGGER roles_system_code_guard BEFORE UPDATE OF code, is_system ON roles
                FOR EACH ROW EXECUTE FUNCTION roles_system_code_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS roles_system_code_guard ON roles;
            DROP TRIGGER IF EXISTS user_roles_two_step_role_guard ON user_roles;
            DROP TRIGGER IF EXISTS user_roles_no_move ON user_roles;
            DROP TRIGGER IF EXISTS a_user_lock_user_roles ON user_roles;
            DROP TRIGGER IF EXISTS user_two_factor_two_step_role_guard ON user_two_factor;
            DROP TRIGGER IF EXISTS user_two_factor_no_move ON user_two_factor;
            DROP TRIGGER IF EXISTS a_user_lock_user_two_factor ON user_two_factor;
            DROP FUNCTION IF EXISTS roles_system_code_guard();
            DROP FUNCTION IF EXISTS foundation_refuse_user_move();
            DROP FUNCTION IF EXISTS foundation_two_step_role_check();
            DROP FUNCTION IF EXISTS foundation_lock_user_row();
            SQL);
    }
};
