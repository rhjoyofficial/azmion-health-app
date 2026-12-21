<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Roles for the WP-09 role editor (plan-WP-09 decisions 29, 30, 53, 55).
 *
 * - roles.no_health_data (true for CE): set once (true never goes back to false; false to true only while the role
 *   holds no health key); a health key is never granted to such a role, and a key such a role holds never becomes a
 *   health key. The grant guard locks the role row and the permission row by a no-op UPDATE first, so a grant and
 *   a flag change serialise (CLAUDE.md lock-only trap).
 * - roles.based_on_role_id: NULL exactly for a system role, otherwise a system role, set once.
 * - The admin role's grants change only on the seed path (`dorodi.permission_seed`, transaction-local, set by
 *   PermissionCatalogueSeeder alone): no DELETE, no UPDATE that moves a grant out or in, no INSERT outside it; no
 *   TRUNCATE of role_permissions at all.
 * - The row version of roles is held by the database (whole row). Every BEFORE UPDATE trigger added here sorts
 *   before zz_row_version and rewrites no column.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE roles
                ADD COLUMN no_health_data boolean NOT NULL DEFAULT false,
                ADD COLUMN based_on_role_id uuid NULL,
                ADD CONSTRAINT roles_based_on_role_id_foreign FOREIGN KEY (based_on_role_id) REFERENCES roles (id) ON DELETE RESTRICT,
                ADD CONSTRAINT roles_based_on_role_check CHECK (is_system = (based_on_role_id IS NULL));

            CREATE INDEX roles_based_on_role_id_index ON roles (based_on_role_id);

            UPDATE roles SET no_health_data = true WHERE code = 'CE';

            -- Set once: true to false never; false to true only while the role holds no health key.
            CREATE OR REPLACE FUNCTION roles_no_health_data_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.no_health_data AND NOT NEW.no_health_data THEN
                    RAISE EXCEPTION 'roles_no_health_data_guard: role % keeps no_health_data for good', OLD.code
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.no_health_data AND NOT OLD.no_health_data AND EXISTS (
                    SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                     WHERE rp.role_id = NEW.id AND p.touches_health_data) THEN
                    RAISE EXCEPTION 'roles_no_health_data_guard: role % holds a permission that touches health data', OLD.code
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER roles_no_health_data_guard BEFORE UPDATE OF no_health_data ON roles
                FOR EACH ROW EXECUTE FUNCTION roles_no_health_data_guard();

            -- A copy goes back to a system role, and to the same one for good.
            CREATE OR REPLACE FUNCTION roles_based_on_role_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.based_on_role_id IS DISTINCT FROM OLD.based_on_role_id THEN
                        RAISE EXCEPTION 'roles_based_on_role_guard: the role a copy goes back to never changes (role %)', OLD.code
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.based_on_role_id IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM roles WHERE id = NEW.based_on_role_id AND is_system) THEN
                    RAISE EXCEPTION 'roles_based_on_role_guard: role % must go back to a system role', NEW.code
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER roles_based_on_role_guard BEFORE INSERT OR UPDATE OF based_on_role_id ON roles
                FOR EACH ROW EXECUTE FUNCTION roles_based_on_role_guard();

            -- No health key for a role with no_health_data. The role row is locked first (a no-op UPDATE), so a flag
            -- change of the role waits for this grant, or this grant for it; for a no-health role the permission row
            -- too, so a health flag put on the key waits as well. A role without the flag needs no permission lock:
            -- it can only gain the flag through the role row this grant holds.
            CREATE OR REPLACE FUNCTION role_permissions_health_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                role_no_health boolean;
                role_code text;
                permission_health boolean;
            BEGIN
                UPDATE roles SET updated_at = updated_at WHERE id = NEW.role_id RETURNING no_health_data, code INTO role_no_health, role_code;
                IF NOT coalesce(role_no_health, false) THEN
                    RETURN NEW;
                END IF;
                UPDATE permissions SET updated_at = updated_at WHERE id = NEW.permission_id RETURNING touches_health_data INTO permission_health;
                IF permission_health THEN
                    RAISE EXCEPTION 'role_permissions_health_guard: role % may hold no permission that touches health data', role_code
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER role_permissions_health_guard BEFORE INSERT OR UPDATE ON role_permissions
                FOR EACH ROW EXECUTE FUNCTION role_permissions_health_guard();

            -- A key a no-health role holds never becomes a health key (the seeder makes the flag follow the file:
            -- it stops here and names the role; the grant is removed first, by a reasoned edit).
            CREATE OR REPLACE FUNCTION permissions_health_flag_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                holder text;
            BEGIN
                IF NEW.touches_health_data AND NOT OLD.touches_health_data THEN
                    SELECT r.code INTO holder FROM role_permissions rp JOIN roles r ON r.id = rp.role_id
                     WHERE rp.permission_id = NEW.id AND r.no_health_data ORDER BY r.code LIMIT 1;
                    IF holder IS NOT NULL THEN
                        RAISE EXCEPTION 'permissions_health_flag_guard: % is held by role %, which has no_health_data; remove the grant first', NEW.key, holder
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER permissions_health_flag_guard BEFORE UPDATE OF touches_health_data ON permissions
                FOR EACH ROW EXECUTE FUNCTION permissions_health_flag_guard();

            -- The admin role's set is fixed by the permission matrix: it changes only on the seed path.
            CREATE OR REPLACE FUNCTION role_permissions_adm_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                adm_id uuid := (SELECT id FROM roles WHERE code = 'ADM');
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.role_id = adm_id THEN
                        RAISE EXCEPTION 'role_permissions_adm_guard: a grant of the admin role is never removed (fixed by the permission matrix)'
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN OLD;
                END IF;
                IF TG_OP = 'UPDATE' AND (OLD.role_id = adm_id OR NEW.role_id = adm_id) THEN
                    RAISE EXCEPTION 'role_permissions_adm_guard: a grant is never moved out of or into the admin role'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' AND NEW.role_id = adm_id
                    AND coalesce(current_setting('dorodi.permission_seed', true), '') <> 'on' THEN
                    RAISE EXCEPTION 'role_permissions_adm_guard: the admin role gets grants only from the permission catalogue seeder'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER role_permissions_adm_guard BEFORE INSERT OR UPDATE OR DELETE ON role_permissions
                FOR EACH ROW EXECUTE FUNCTION role_permissions_adm_guard();
            CREATE TRIGGER role_permissions_no_truncate BEFORE TRUNCATE ON role_permissions
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);

        RowVersion::guard('roles');
    }

    public function down(): void
    {
        RowVersion::unguard('roles');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS role_permissions_no_truncate ON role_permissions;
            DROP TRIGGER IF EXISTS role_permissions_adm_guard ON role_permissions;
            DROP FUNCTION IF EXISTS role_permissions_adm_guard();
            DROP TRIGGER IF EXISTS permissions_health_flag_guard ON permissions;
            DROP FUNCTION IF EXISTS permissions_health_flag_guard();
            DROP TRIGGER IF EXISTS role_permissions_health_guard ON role_permissions;
            DROP FUNCTION IF EXISTS role_permissions_health_guard();
            DROP TRIGGER IF EXISTS roles_based_on_role_guard ON roles;
            DROP FUNCTION IF EXISTS roles_based_on_role_guard();
            DROP TRIGGER IF EXISTS roles_no_health_data_guard ON roles;
            DROP FUNCTION IF EXISTS roles_no_health_data_guard();
            DROP INDEX IF EXISTS roles_based_on_role_id_index;
            ALTER TABLE roles
                DROP CONSTRAINT IF EXISTS roles_based_on_role_check,
                DROP CONSTRAINT IF EXISTS roles_based_on_role_id_foreign,
                DROP COLUMN IF EXISTS based_on_role_id,
                DROP COLUMN IF EXISTS no_health_data;
            SQL);
    }
};
