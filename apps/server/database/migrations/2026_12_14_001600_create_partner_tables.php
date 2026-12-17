<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M13 partners (spec/02 section 14; FR-SVC-05, 09): partners, partner_users, partner_services.
 *
 * partners
 * - upazila_id -> areas RESTRICT with core_area_level_guard('upazila_id', 'upazila') (plan-WP-05 decision 2; the
 *   function is the lead's, migration 001200).
 * - kind never changes (R13): a partner of another kind is a new row. Because it is immutable, the kind checks of
 *   other tables (insurance_claims insurer here, prescription_shares pharmacy in 001900) need no lock.
 * - Extra (departure): every element of areas_served is an upazila (an array cannot carry a FK) and has no NULL
 *   element; an area that a partner serves cannot be deleted (areas_partner_served_guard on areas).
 *   The partner guard makes a no-op UPDATE of the named areas, so a concurrent area delete serialises with it
 *   (verifier round 2 LOW C).
 *
 * partner_users (R2, R17)
 * - partner_id and user_id never change; revoked_at is set once and never goes back to NULL; a row is created
 *   active (revoked_at NULL). CHECK partner_users_revoked_check: revoked_at not before created_at (decision 15).
 * - Mirror (R17): setting revoked_at also revokes the scoped user_roles row (role PU, scope_type 'partner',
 *   scope_id = partner_id), which is what Policies read. At COMMIT (deferred) an active partner_users row must have
 *   its active mirror; the check runs when a partner_users row is inserted and (extra) when a live partner-scoped
 *   user_roles row is updated or deleted, so the mirror cannot be revoked behind an active partner user. The check
 *   first makes a no-op UPDATE of the user's row, so the two sides serialise (repo CLAUDE.md: lock-only guards fail
 *   at REPEATABLE READ).
 * - An active partner user is never deleted (revoke first; deleting it would leave the mirror role live);
 *   TRUNCATE refused.
 *
 * partner_services
 * - partner_id and code never change (R13), so service_order_items can check "the service belongs to the order's
 *   partner" without a lock. partner_id CASCADE as spec/02 says (service_order_items RESTRICT keeps used services).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE partners (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL,
                name text NOT NULL,
                upazila_id uuid NULL,
                areas_served uuid[] NOT NULL DEFAULT '{}',
                phone text NULL,
                address text NULL,
                status text NOT NULL,
                is_sample boolean NOT NULL DEFAULT false,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT partners_upazila_id_foreign FOREIGN KEY (upazila_id) REFERENCES areas (id) ON DELETE RESTRICT,
                CONSTRAINT partners_kind_check CHECK (kind IN ('lab','pharmacy','nursing','physio','clinic','hospital','insurer')),
                CONSTRAINT partners_status_check CHECK (status IN ('active','paused','ended')),
                CONSTRAINT partners_areas_served_check CHECK (array_position(areas_served, NULL) IS NULL)
            );
            -- Q: partners of a kind (admin list, order routing).
            CREATE INDEX partners_kind_status_index ON partners (kind, status);
            -- Q: partners serving my upazila.
            CREATE INDEX partners_areas_served_index ON partners USING gin (areas_served);
            CREATE INDEX partners_upazila_id_index ON partners (upazila_id) WHERE upazila_id IS NOT NULL;

            CREATE TRIGGER partners_area_level_guard BEFORE INSERT OR UPDATE OF upazila_id ON partners
                FOR EACH ROW EXECUTE FUNCTION core_area_level_guard('upazila_id', 'upazila');

            CREATE OR REPLACE FUNCTION partners_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_named bigint;
                v_found bigint;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.kind IS DISTINCT FROM OLD.kind THEN
                    RAISE EXCEPTION 'partner %: kind never changes (a partner of another kind is a new row)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                -- Verifier round 2 LOW C: a no-op UPDATE of every named upazila, not a plain read, so a concurrent
                -- DELETE of one of them waits for this row (and areas_partner_served_guard then sees it) or, if the
                -- delete came first, this UPDATE finds the area gone (READ COMMITTED) or fails to serialise.
                SELECT count(DISTINCT area_id) INTO v_named FROM unnest(NEW.areas_served) AS s(area_id) WHERE area_id IS NOT NULL;
                IF v_named > 0 THEN
                    UPDATE areas SET updated_at = updated_at WHERE id = ANY (NEW.areas_served) AND level = 'upazila';
                    GET DIAGNOSTICS v_found = ROW_COUNT;
                    IF v_found <> v_named THEN
                        RAISE EXCEPTION 'partner %: every area in areas_served must be an existing upazila', NEW.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER partners_guard BEFORE INSERT OR UPDATE OF kind, areas_served ON partners
                FOR EACH ROW EXECUTE FUNCTION partners_guard();

            CREATE OR REPLACE FUNCTION areas_partner_served_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM partners WHERE areas_served @> ARRAY[OLD.id]) THEN
                    RAISE EXCEPTION 'area % is served by a partner (partners.areas_served) and cannot be deleted', OLD.id
                        USING ERRCODE = 'foreign_key_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER areas_partner_served_guard BEFORE DELETE ON areas
                FOR EACH ROW EXECUTE FUNCTION areas_partner_served_guard();

            CREATE TABLE partner_users (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                partner_id uuid NOT NULL,
                user_id uuid NOT NULL,
                role text NOT NULL,
                revoked_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT partner_users_partner_id_foreign FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE RESTRICT,
                CONSTRAINT partner_users_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                -- Also serves the partner_id foreign key.
                CONSTRAINT partner_users_partner_user_unique UNIQUE (partner_id, user_id),
                CONSTRAINT partner_users_role_check CHECK (role IN ('staff','manager')),
                CONSTRAINT partner_users_revoked_check CHECK (revoked_at IS NULL OR revoked_at >= created_at)
            );
            -- Q: the partners a login works for (also serves the user_id foreign key).
            CREATE INDEX partner_users_user_id_index ON partner_users (user_id);

            CREATE OR REPLACE FUNCTION partner_users_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.revoked_at IS NOT NULL THEN
                        RAISE EXCEPTION 'a partner user is created active (revoked_at NULL), not already revoked'
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.partner_id, NEW.user_id) IS DISTINCT FROM (OLD.partner_id, OLD.user_id) THEN
                    RAISE EXCEPTION 'partner user %: partner and user never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS DISTINCT FROM OLD.revoked_at THEN
                    RAISE EXCEPTION 'partner user %: revoked_at is set once and never changes (a new grant is a new row)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER partner_users_guard BEFORE INSERT OR UPDATE ON partner_users
                FOR EACH ROW EXECUTE FUNCTION partner_users_guard();

            -- R17: revoking the partner user revokes the scoped role Policies read.
            CREATE OR REPLACE FUNCTION partner_users_revoke_sync() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                UPDATE user_roles ur SET revoked_at = NEW.revoked_at, updated_at = now()
                    FROM roles r
                    WHERE r.id = ur.role_id AND r.code = 'PU' AND ur.user_id = NEW.user_id
                      AND ur.scope_type = 'partner' AND ur.scope_id = NEW.partner_id AND ur.revoked_at IS NULL;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER partner_users_revoke_sync AFTER UPDATE OF revoked_at ON partner_users
                FOR EACH ROW
                WHEN (OLD.revoked_at IS NULL AND NEW.revoked_at IS NOT NULL)
                EXECUTE FUNCTION partner_users_revoke_sync();

            -- R17 at COMMIT: an active partner user has its active mirror role.
            CREATE OR REPLACE FUNCTION partner_users_assert_mirrored(p_partner uuid, p_user uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            BEGIN
                -- A no-op UPDATE, not only a lock: a partner user added and its mirror revoked at the same moment
                -- serialise here; at READ COMMITTED the second re-reads with the first's rows in view, at
                -- REPEATABLE READ it gets a serialization error (repo CLAUDE.md).
                UPDATE users SET updated_at = updated_at WHERE id = p_user;
                IF EXISTS (SELECT 1 FROM partner_users
                           WHERE partner_id = p_partner AND user_id = p_user AND revoked_at IS NULL)
                   AND NOT EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id
                                   WHERE r.code = 'PU' AND ur.user_id = p_user AND ur.scope_type = 'partner'
                                     AND ur.scope_id = p_partner AND ur.revoked_at IS NULL) THEN
                    RAISE EXCEPTION 'partner user (partner %, user %) is active without its active user_roles row (role PU, scope partner)',
                        p_partner, p_user USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION partner_users_mirror_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM partner_users_assert_mirrored(NEW.partner_id, NEW.user_id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER partner_users_mirror_check AFTER INSERT ON partner_users
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION partner_users_mirror_check();

            CREATE OR REPLACE FUNCTION user_roles_partner_mirror_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM partner_users_assert_mirrored(OLD.scope_id, OLD.user_id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER user_roles_partner_mirror_check AFTER UPDATE OR DELETE ON user_roles
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (OLD.scope_type = 'partner' AND OLD.revoked_at IS NULL)
                EXECUTE FUNCTION user_roles_partner_mirror_check();

            CREATE OR REPLACE FUNCTION partner_users_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'partner_users: TRUNCATE refused (active partner users mirror live roles)'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.revoked_at IS NULL THEN
                    RAISE EXCEPTION 'partner user % is active: revoke it first (its mirror role would stay live)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER partner_users_delete_guard BEFORE DELETE ON partner_users
                FOR EACH ROW EXECUTE FUNCTION partner_users_delete_guard();
            CREATE TRIGGER partner_users_no_truncate BEFORE TRUNCATE ON partner_users
                FOR EACH STATEMENT EXECUTE FUNCTION partner_users_delete_guard();

            CREATE TABLE partner_services (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                partner_id uuid NOT NULL,
                kind text NOT NULL,
                code text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                price_taka bigint NOT NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT partner_services_partner_id_foreign FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE CASCADE,
                -- Q: a partner's price list (also serves the partner_id foreign key).
                CONSTRAINT partner_services_partner_code_unique UNIQUE (partner_id, code),
                CONSTRAINT partner_services_kind_check CHECK (kind IN
                    ('lab_test','home_collection_fee','nursing_visit','physio_session','delivery_fee','clinic_visit')),
                CONSTRAINT partner_services_price_taka_check CHECK (price_taka >= 0)
            );

            CREATE OR REPLACE FUNCTION partner_services_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.partner_id, NEW.code) IS DISTINCT FROM (OLD.partner_id, OLD.code) THEN
                    RAISE EXCEPTION 'partner service %: partner and code never change (a new service is a new row)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER partner_services_guard BEFORE UPDATE OF partner_id, code ON partner_services
                FOR EACH ROW EXECUTE FUNCTION partner_services_guard();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS partner_services;
            DROP TRIGGER IF EXISTS user_roles_partner_mirror_check ON user_roles;
            DROP TABLE IF EXISTS partner_users;
            DROP TRIGGER IF EXISTS areas_partner_served_guard ON areas;
            DROP TABLE IF EXISTS partners;
            DROP FUNCTION IF EXISTS partner_services_guard();
            DROP FUNCTION IF EXISTS partner_users_delete_guard();
            DROP FUNCTION IF EXISTS user_roles_partner_mirror_check();
            DROP FUNCTION IF EXISTS partner_users_mirror_check();
            DROP FUNCTION IF EXISTS partner_users_assert_mirrored(uuid, uuid);
            DROP FUNCTION IF EXISTS partner_users_revoke_sync();
            DROP FUNCTION IF EXISTS partner_users_guard();
            DROP FUNCTION IF EXISTS areas_partner_served_guard();
            DROP FUNCTION IF EXISTS partners_guard();
            SQL);
    }
};
