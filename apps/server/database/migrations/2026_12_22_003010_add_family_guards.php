<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decision 12: the family rules the database holds (closes plan-WP-03 "Carried to later plans", family
 * groups), and the row-version guard of `persons` (decision 8).
 *
 * - family_members.family_group_id becomes RESTRICT (was CASCADE): a group with member rows is never deleted; a
 *   dissolved group keeps its rows as history.
 * - family_members_role_guard: member_role is frozen except holder <-> adult (the hand-over); a row never moves to
 *   another group or person; a dependant row's person has no login, a holder or adult row's person has one. It is an
 *   AFTER trigger whose name sorts after family_members_last_adult_guard, so a demotion or a move that would also
 *   strand a dependant keeps its last-adult message (departure W8S1-1: the plan said BEFORE; the refusal is the same).
 * - The holder member row is the single truth: family_groups.holder_member_id with the two-column FK
 *   (holder_member_id, id) -> family_members (id, family_group_id), DEFERRABLE INITIALLY DEFERRED (the group and its
 *   first member row are written in one transaction). holder_user_id stays, derived: a BEFORE trigger writes it from
 *   the login of the pointed member row and refuses a statement that sets it to anything else; commit-time checks
 *   confirm the pointed row is the holder and holder_user_id is its login.
 * - One live holder per group and one held group per person (partial UNIQUEs).
 * - The member limit: the last-adult function also counts, when a member row becomes active, the active members plus
 *   the pending family_adult invitations against max_members_snapshot; a trigger on account_invitations makes the
 *   same no-op UPDATE of the group row and the same count. A leave is never refused by the limit.
 * - persons.user_id cannot change on a person with a live holder or adult row, and may be set on an active dependant
 *   only when the same transaction ends that dependant row (deferred check; the own-account move, decision 38).
 * - RowVersion::guard('persons'), a whole-row guard, as the last line of up(); every trigger of this migration on
 *   persons sorts before zz_row_version and none rewrites a column, so the no-op lock of ETag::check() stays a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE family_members
                DROP CONSTRAINT family_members_family_group_id_foreign,
                ADD CONSTRAINT family_members_family_group_id_foreign FOREIGN KEY (family_group_id)
                    REFERENCES family_groups (id) ON DELETE RESTRICT,
                ADD CONSTRAINT family_members_id_group_unique UNIQUE (id, family_group_id);

            -- The holder member row as the single truth, filled from the existing holder rows.
            ALTER TABLE family_groups ADD COLUMN holder_member_id uuid NULL;
            UPDATE family_groups g SET holder_member_id = (
                SELECT m.id FROM family_members m
                WHERE m.family_group_id = g.id AND m.member_role = 'holder'
                ORDER BY (m.left_at IS NULL) DESC, m.joined_at DESC, m.id DESC
                LIMIT 1);
            DO $$
            DECLARE
                missing text;
            BEGIN
                SELECT string_agg(id::text, ', ' ORDER BY id) INTO missing FROM family_groups WHERE holder_member_id IS NULL;
                IF missing IS NOT NULL THEN
                    RAISE EXCEPTION 'family groups with no holder member row (give each a holder row, then migrate again): %', missing;
                END IF;
            END;
            $$;
            ALTER TABLE family_groups
                ALTER COLUMN holder_member_id SET NOT NULL,
                ADD CONSTRAINT family_groups_holder_member_foreign FOREIGN KEY (holder_member_id, id)
                    REFERENCES family_members (id, family_group_id) DEFERRABLE INITIALLY DEFERRED;
            CREATE INDEX family_groups_holder_member_id_index ON family_groups (holder_member_id);

            CREATE UNIQUE INDEX family_members_one_holder ON family_members (family_group_id)
                WHERE member_role = 'holder' AND left_at IS NULL;
            CREATE UNIQUE INDEX family_members_one_held_group ON family_members (person_id)
                WHERE member_role = 'holder' AND left_at IS NULL;

            -- holder_user_id is derived from the pointed member row. A new group is written before its holder row: the
            -- value given stands until the commit-time check below compares it.
            CREATE OR REPLACE FUNCTION family_groups_holder_user_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                derived uuid;
            BEGIN
                SELECT p.user_id INTO derived
                FROM family_members m JOIN persons p ON p.id = m.person_id
                WHERE m.id = NEW.holder_member_id AND m.family_group_id = NEW.id;
                IF NOT FOUND THEN
                    RETURN NEW;
                END IF;
                IF NEW.holder_user_id IS DISTINCT FROM derived
                   AND (TG_OP = 'INSERT' OR NEW.holder_user_id IS DISTINCT FROM OLD.holder_user_id) THEN
                    RAISE EXCEPTION 'family_groups.holder_user_id of group % is the login of its holder member row; it cannot be set to another user (family_groups_holder_user_guard)', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                NEW.holder_user_id := derived;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER family_groups_holder_user_guard BEFORE INSERT OR UPDATE OF holder_member_id, holder_user_id ON family_groups
                FOR EACH ROW EXECUTE FUNCTION family_groups_holder_user_guard();

            -- At commit: the pointed row is the group's holder row and holder_user_id is its login.
            CREATE OR REPLACE FUNCTION family_groups_holder_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                grp record;
                pointed record;
            BEGIN
                SELECT g.id, g.holder_member_id, g.holder_user_id INTO grp FROM family_groups g WHERE g.id = NEW.id;
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                SELECT fm.member_role, p.user_id INTO pointed
                FROM family_members fm JOIN persons p ON p.id = fm.person_id
                WHERE fm.id = grp.holder_member_id AND fm.family_group_id = grp.id;
                -- No such row in this group: the FK family_groups_holder_member_foreign refuses it at the same moment.
                IF NOT FOUND THEN
                    RETURN NULL;
                END IF;
                IF pointed.member_role <> 'holder' THEN
                    RAISE EXCEPTION 'family group % points at member row % that is not its holder row (family_groups_holder_check)', grp.id, grp.holder_member_id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF grp.holder_user_id IS DISTINCT FROM pointed.user_id THEN
                    RAISE EXCEPTION 'family group % holder_user_id is not the login of its holder row (family_groups_holder_check)', grp.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER family_groups_holder_check
                AFTER INSERT OR UPDATE OF holder_member_id, holder_user_id ON family_groups
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION family_groups_holder_check();

            CREATE OR REPLACE FUNCTION family_members_holder_pointer_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM family_groups g JOIN family_members fm ON fm.id = g.holder_member_id
                           WHERE g.holder_member_id = NEW.id AND fm.member_role <> 'holder') THEN
                    RAISE EXCEPTION 'member row % is no longer a holder but its group still points at it; move holder_member_id in the same transaction (family_groups_holder_check)', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER family_members_holder_pointer_check
                AFTER UPDATE OF member_role ON family_members
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION family_members_holder_pointer_check();

            -- Roles frozen except the hand-over; no move; the login rule when a row is inserted or becomes active.
            CREATE OR REPLACE FUNCTION family_members_role_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                login uuid;
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.family_group_id IS DISTINCT FROM OLD.family_group_id OR NEW.person_id IS DISTINCT FROM OLD.person_id THEN
                        RAISE EXCEPTION 'family member row % cannot move to another group or person (family_members_no_move)', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.member_role IS DISTINCT FROM OLD.member_role
                       AND NOT (OLD.member_role IN ('holder','adult') AND NEW.member_role IN ('holder','adult')) THEN
                        RAISE EXCEPTION 'family member row % cannot change from % to %; only holder and adult swap (family_members_role_guard)', OLD.id, OLD.member_role, NEW.member_role
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF TG_OP = 'INSERT' OR (NEW.left_at IS NULL AND (OLD.left_at IS NOT NULL OR NEW.member_role IS DISTINCT FROM OLD.member_role)) THEN
                    SELECT user_id INTO login FROM persons WHERE id = NEW.person_id;
                    IF NEW.member_role = 'dependant' AND login IS NOT NULL THEN
                        RAISE EXCEPTION 'a dependant has no login, and person % has one (family_members_login_rule)', NEW.person_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.member_role IN ('holder','adult') AND login IS NULL THEN
                        RAISE EXCEPTION 'a family holder or adult needs a login, and person % has none (family_members_login_rule)', NEW.person_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER family_members_role_guard AFTER INSERT OR UPDATE ON family_members
                FOR EACH ROW EXECUTE FUNCTION family_members_role_guard();

            -- The last-adult rule of WP-03, plus the member limit when a member row becomes active.
            CREATE OR REPLACE FUNCTION family_members_last_adult_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                group_ids uuid[];
                group_id uuid;
                member_limit smallint;
                taken integer;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    group_ids := ARRAY[NEW.family_group_id];
                ELSIF TG_OP = 'DELETE' THEN
                    group_ids := ARRAY[OLD.family_group_id];
                ELSE
                    group_ids := ARRAY[OLD.family_group_id, NEW.family_group_id];
                END IF;

                FOREACH group_id IN ARRAY group_ids LOOP
                    -- Serialise member changes of one group. A real (no-op) UPDATE, not only a lock: at REPEATABLE
                    -- READ a concurrent change of the same group then raises a serialization error.
                    UPDATE family_groups SET updated_at = updated_at WHERE id = group_id;
                    IF EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role = 'dependant')
                       AND NOT EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role IN ('holder','adult')) THEN
                        RAISE EXCEPTION 'family group % would keep active dependants with no active adult (last-adult rule)', group_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END LOOP;

                -- plan-WP-08 decision 12: the limit counts only when a member row becomes active, so a leave is never
                -- refused, even in a group an older, higher limit left over-full.
                IF (TG_OP = 'INSERT' AND NEW.left_at IS NULL)
                   OR (TG_OP = 'UPDATE' AND OLD.left_at IS NOT NULL AND NEW.left_at IS NULL) THEN
                    SELECT max_members_snapshot INTO member_limit FROM family_groups WHERE id = NEW.family_group_id;
                    SELECT (SELECT count(*) FROM family_members WHERE family_group_id = NEW.family_group_id AND left_at IS NULL)
                         + (SELECT count(*) FROM account_invitations WHERE family_group_id = NEW.family_group_id
                              AND kind = 'family_adult' AND status = 'pending' AND expires_at > now())
                      INTO taken;
                    IF taken > member_limit THEN
                        RAISE EXCEPTION 'family group % is full: % of % places taken (family member limit)', NEW.family_group_id, taken, member_limit
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;

                RETURN NULL;
            END;
            $$;

            -- A family_adult invitation takes a place: the same group lock and count as a member write.
            CREATE OR REPLACE FUNCTION account_invitations_family_limit() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                member_limit smallint;
                taken integer;
            BEGIN
                IF NEW.kind <> 'family_adult' OR NEW.status <> 'pending' THEN
                    RETURN NEW;
                END IF;
                UPDATE family_groups SET updated_at = updated_at WHERE id = NEW.family_group_id;
                SELECT max_members_snapshot INTO member_limit FROM family_groups WHERE id = NEW.family_group_id;
                SELECT 1
                     + (SELECT count(*) FROM family_members WHERE family_group_id = NEW.family_group_id AND left_at IS NULL)
                     + (SELECT count(*) FROM account_invitations WHERE family_group_id = NEW.family_group_id
                          AND kind = 'family_adult' AND status = 'pending' AND expires_at > now())
                  INTO taken;
                IF taken > member_limit THEN
                    RAISE EXCEPTION 'family group % is full: % of % places taken (family member limit)', NEW.family_group_id, taken, member_limit
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER account_invitations_family_limit BEFORE INSERT ON account_invitations
                FOR EACH ROW EXECUTE FUNCTION account_invitations_family_limit();

            -- A live holder or adult keeps their login; derived holder_user_id and every manager's rights hang on it.
            CREATE OR REPLACE FUNCTION persons_family_login_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.user_id IS DISTINCT FROM OLD.user_id AND EXISTS (
                    SELECT 1 FROM family_members
                    WHERE person_id = OLD.id AND left_at IS NULL AND member_role IN ('holder','adult')) THEN
                    RAISE EXCEPTION 'persons.user_id of person % cannot change while it is an active holder or adult of a family group (persons_family_login_guard)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER persons_family_login_guard BEFORE UPDATE OF user_id ON persons
                FOR EACH ROW EXECUTE FUNCTION persons_family_login_guard();

            CREATE OR REPLACE FUNCTION persons_dependant_login_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM persons p JOIN family_members fm ON fm.person_id = p.id
                           WHERE p.id = NEW.id AND p.user_id IS NOT NULL AND fm.left_at IS NULL AND fm.member_role = 'dependant') THEN
                    RAISE EXCEPTION 'person % has a login and is still an active dependant; end the dependant row in the same transaction (persons_dependant_login_check)', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER persons_dependant_login_check AFTER UPDATE OF user_id ON persons
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION persons_dependant_login_check();
            SQL);

        RowVersion::guard('persons');
    }

    public function down(): void
    {
        RowVersion::unguard('persons');

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS persons_dependant_login_check ON persons;
            DROP TRIGGER IF EXISTS persons_family_login_guard ON persons;
            DROP TRIGGER IF EXISTS account_invitations_family_limit ON account_invitations;
            DROP TRIGGER IF EXISTS family_members_role_guard ON family_members;
            DROP TRIGGER IF EXISTS family_members_holder_pointer_check ON family_members;
            DROP TRIGGER IF EXISTS family_groups_holder_check ON family_groups;
            DROP TRIGGER IF EXISTS family_groups_holder_user_guard ON family_groups;
            DROP FUNCTION IF EXISTS persons_dependant_login_check();
            DROP FUNCTION IF EXISTS persons_family_login_guard();
            DROP FUNCTION IF EXISTS account_invitations_family_limit();
            DROP FUNCTION IF EXISTS family_members_role_guard();
            DROP FUNCTION IF EXISTS family_members_holder_pointer_check();
            DROP FUNCTION IF EXISTS family_groups_holder_check();
            DROP FUNCTION IF EXISTS family_groups_holder_user_guard();

            DROP INDEX IF EXISTS family_members_one_held_group;
            DROP INDEX IF EXISTS family_members_one_holder;
            ALTER TABLE family_groups DROP CONSTRAINT IF EXISTS family_groups_holder_member_foreign;
            DROP INDEX IF EXISTS family_groups_holder_member_id_index;
            ALTER TABLE family_groups DROP COLUMN IF EXISTS holder_member_id;
            ALTER TABLE family_members
                DROP CONSTRAINT IF EXISTS family_members_id_group_unique,
                DROP CONSTRAINT family_members_family_group_id_foreign,
                ADD CONSTRAINT family_members_family_group_id_foreign FOREIGN KEY (family_group_id)
                    REFERENCES family_groups (id) ON DELETE CASCADE;

            -- The WP-03 body, word for word (plan-WP-03 decision 4).
            CREATE OR REPLACE FUNCTION family_members_last_adult_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                group_ids uuid[];
                group_id uuid;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    group_ids := ARRAY[NEW.family_group_id];
                ELSIF TG_OP = 'DELETE' THEN
                    group_ids := ARRAY[OLD.family_group_id];
                ELSE
                    group_ids := ARRAY[OLD.family_group_id, NEW.family_group_id];
                END IF;

                FOREACH group_id IN ARRAY group_ids LOOP
                    -- Serialise member changes of one group. A real (no-op) UPDATE, not only a lock: at REPEATABLE
                    -- READ a concurrent change of the same group then raises a serialization error.
                    UPDATE family_groups SET updated_at = updated_at WHERE id = group_id;
                    IF EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role = 'dependant')
                       AND NOT EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role IN ('holder','adult')) THEN
                        RAISE EXCEPTION 'family group % would keep active dependants with no active adult (last-adult rule)', group_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END LOOP;

                RETURN NULL;
            END;
            $$;
            SQL);
    }
};
