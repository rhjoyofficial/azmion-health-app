<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * plan-WP-08 decisions 12, 29, 33 and 51 (CR-28): the days between the accept of a deletion and the erasure.
 *
 * - "Switched off" is one fact: a data_rights_requests row of type deletion with the status switched_off. It names who
 *   accepted, when, and the last day (erase_after), which only ever moves later. users.closed_at mirrors it for a
 *   patient login, because Foundation reads no Accounts table; a check at commit refuses any difference.
 * - A deletion never goes from work to done. It is switched off for at least 14 days first, and done only after its
 *   last day and three full days after the last notice. These rules read the row alone, never now(), because the tests
 *   move the clock. They stand in the trigger and not in a CHECK: a deletion that ended before this migration has none
 *   of the columns and stays legal.
 * - stopped_by is one word of a shape, never of a list: a later module brings its own blocker's word.
 * - A switched-off adult is no active adult for the last-adult rule, but still takes a place in the family. So the write
 *   that switches an adult off asks that rule itself, and holds the families of the person like a change of a member row.
 * - A guard that only reads another row holds nothing under two transactions (CLAUDE.md): the write that starts or ends a
 *   wait makes a real no-op UPDATE of the family rows at once and of the person row at commit. Whoever switches a person off
 *   or on has taken them before, in the order of decision 33 (families, persons, logins, the request).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                wrong integer;
                ids text;
            BEGIN
                SELECT count(*), string_agg(id::text, ', ' ORDER BY id) INTO wrong, ids FROM users
                WHERE (status = 'closed' AND closed_at IS NULL) OR (status = 'active' AND closed_at IS NOT NULL)
                   -- Nobody is switched off yet, so no patient login has a time: the check at commit would refuse every later
                   -- change of such a login, its unlock included.
                   OR (account_kind = 'patient' AND status <> 'erased' AND closed_at IS NOT NULL);
                IF wrong > 0 THEN
                    RAISE EXCEPTION '% logins are closed with no closed_at, or active with one, or of a patient with one and no accepted deletion (repair each, then migrate again): %', wrong, ids;
                END IF;
            END;
            $$;
            ALTER TABLE users ADD CONSTRAINT users_status_closed_at_check CHECK (
                (status <> 'closed' OR closed_at IS NOT NULL) AND (status <> 'active' OR closed_at IS NULL));

            ALTER TABLE data_rights_requests
                ADD COLUMN accepted_by uuid NULL
                    CONSTRAINT data_rights_requests_accepted_by_foreign REFERENCES users (id) ON DELETE RESTRICT,
                ADD COLUMN switched_off_at timestamptz(6) NULL,
                ADD COLUMN erase_after timestamptz(6) NULL,
                ADD COLUMN last_notice_at timestamptz(6) NULL,
                ADD COLUMN last_notice_to uuid[] NULL,
                ADD COLUMN stopped_at timestamptz(6) NULL,
                ADD COLUMN stopped_by text NULL,
                DROP CONSTRAINT data_rights_requests_status_check,
                ADD CONSTRAINT data_rights_requests_status_check CHECK (status IN
                    ('received','in_progress','waiting_patient','switched_off','done','refused','cancelled')),
                ADD CONSTRAINT data_rights_requests_switched_off_check CHECK (status <> 'switched_off' OR (type = 'deletion'
                    AND accepted_by IS NOT NULL AND switched_off_at IS NOT NULL AND erase_after IS NOT NULL)),
                ADD CONSTRAINT data_rights_requests_wait_columns_check CHECK (
                    (type = 'deletion' AND status IN ('switched_off','done','cancelled'))
                    OR num_nonnulls(accepted_by, switched_off_at, erase_after, last_notice_at, last_notice_to, stopped_at, stopped_by) = 0),
                ADD CONSTRAINT data_rights_requests_stopped_check CHECK ((stopped_at IS NULL) = (stopped_by IS NULL)),
                ADD CONSTRAINT data_rights_requests_stopped_by_check CHECK (stopped_by IS NULL OR stopped_by ~ '^[a-z][a-z0-9_]{0,62}$'),
                ADD CONSTRAINT data_rights_requests_last_notice_check CHECK ((last_notice_at IS NULL) = (last_notice_to IS NULL)),
                -- Two people when operations opened the request: whoever opened it never accepts it (decision 33).
                ADD CONSTRAINT data_rights_requests_two_people_check CHECK (origin <> 'operations' OR accepted_by IS NULL
                    OR (requested_by IS NOT NULL AND accepted_by <> requested_by));
            CREATE INDEX data_rights_requests_accepted_by_index ON data_rights_requests (accepted_by);
            -- Q: RunDueDeletionsJob (oldest last day first).
            CREATE INDEX data_rights_requests_erase_after_index ON data_rights_requests (erase_after) WHERE status = 'switched_off';
            -- Also serves "is this person off" (Support\SwitchedOff), as long as type and status stand there as literals.
            DROP INDEX data_rights_requests_open_unique;
            CREATE UNIQUE INDEX data_rights_requests_open_unique ON data_rights_requests (person_id, type)
                WHERE status IN ('received','in_progress','waiting_patient','switched_off') AND type IN ('export','deletion');

            CREATE OR REPLACE FUNCTION data_rights_requests_transition_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                closed text[] := ARRAY['done','refused','cancelled'];
                deletion boolean := NEW.type = 'deletion';
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status = ANY (closed) THEN
                        -- An erasure empties what was typed, the question and the answer; nobody writes another one.
                        IF (to_jsonb(NEW) - ARRAY['details_enc','outcome_enc','updated_at']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['details_enc','outcome_enc','updated_at'])
                           OR (NEW.details_enc IS DISTINCT FROM OLD.details_enc AND NEW.details_enc IS NOT NULL)
                           OR (NEW.outcome_enc IS DISTINCT FROM OLD.outcome_enc AND NEW.outcome_enc IS NOT NULL) THEN
                            RAISE EXCEPTION 'data rights request % is % and cannot change (data_rights_requests_transition_guard)', OLD.id, OLD.status
                                USING ERRCODE = 'restrict_violation';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'received' AND NEW.status IN ('in_progress','cancelled'))
                        OR (OLD.status = 'received' AND NEW.status = 'switched_off' AND deletion)
                        OR (OLD.status = 'in_progress' AND NEW.status IN ('waiting_patient','refused','cancelled'))
                        OR (OLD.status = 'in_progress' AND NEW.status = 'done' AND NOT deletion)
                        OR (OLD.status = 'in_progress' AND NEW.status = 'switched_off' AND deletion)
                        OR (OLD.status = 'waiting_patient' AND NEW.status IN ('in_progress','cancelled'))
                        OR (OLD.status = 'switched_off' AND NEW.status IN ('cancelled','in_progress','done'))) THEN
                        RAISE EXCEPTION 'data rights request % cannot go from % to % (data_rights_requests_transition_guard)', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                    -- While switched off, and in the step to done: the promised day never moves earlier, and who accepted
                    -- and when stay as written.
                    IF OLD.status = 'switched_off' AND NEW.status IN ('switched_off','done')
                       AND (NEW.erase_after < OLD.erase_after OR NEW.switched_off_at IS DISTINCT FROM OLD.switched_off_at
                            OR NEW.accepted_by IS DISTINCT FROM OLD.accepted_by) THEN
                        RAISE EXCEPTION 'data rights request %: the last day of a switched-off person never moves earlier (data_rights_requests_transition_guard)', OLD.id
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                IF NEW.status = 'switched_off' AND (TG_OP = 'INSERT' OR OLD.status <> 'switched_off')
                   AND NEW.erase_after < NEW.switched_off_at + interval '14 days' THEN
                    RAISE EXCEPTION 'data rights request %: a switched-off person has at least 14 days to come back (data_rights_requests_transition_guard)', NEW.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status = ANY (closed) AND NEW.closed_at IS NULL THEN
                    NEW.closed_at := now();
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.status = 'switched_off' AND NEW.status = 'done'
                   AND (NEW.accepted_by IS NULL OR NEW.switched_off_at IS NULL OR NEW.erase_after IS NULL OR NEW.last_notice_at IS NULL
                        OR NEW.closed_at < NEW.erase_after OR NEW.closed_at < NEW.last_notice_at + interval '3 days') THEN
                    RAISE EXCEPTION 'data rights request %: a deletion ends only after its last day and three days after the last notice (data_rights_requests_transition_guard)', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            -- The login says the same as the request, at commit (decision 51). Patient logins only: nothing here closes others.
            CREATE OR REPLACE FUNCTION users_closed_with_deletion_check(login uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                shut boolean;
            BEGIN
                -- An erased login has no deletion that still waits, whatever its closed_at says.
                SELECT closed_at IS NOT NULL AND status <> 'erased' INTO shut FROM users WHERE id = login AND account_kind = 'patient';
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                IF shut IS DISTINCT FROM EXISTS (SELECT 1 FROM persons p JOIN data_rights_requests r ON r.person_id = p.id
                        WHERE p.user_id = login AND r.type = 'deletion' AND r.status = 'switched_off') THEN
                    RAISE EXCEPTION 'login %: closed_at is set exactly while its person has a switched-off deletion (users_closed_with_deletion_guard)', login
                        USING ERRCODE = 'restrict_violation';
                END IF;
            END;
            $$;
            CREATE OR REPLACE FUNCTION users_closed_with_deletion_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'users' THEN
                    PERFORM users_closed_with_deletion_check(NEW.id);
                ELSIF TG_TABLE_NAME = 'persons' THEN
                    PERFORM users_closed_with_deletion_check(login) FROM (SELECT DISTINCT unnest(ARRAY[OLD.user_id, NEW.user_id]) AS login) l WHERE login IS NOT NULL;
                ELSE
                    -- The start or the end of a wait: a real no-op UPDATE of the person, so that a login given to this person in
                    -- another transaction waits, or is seen, or starts again (REPEATABLE READ).
                    IF (TG_OP <> 'DELETE' AND NEW.type = 'deletion' AND NEW.status = 'switched_off')
                       OR (TG_OP <> 'INSERT' AND OLD.type = 'deletion' AND OLD.status = 'switched_off') THEN
                        UPDATE persons SET updated_at = updated_at
                        WHERE (TG_OP <> 'INSERT' AND id = OLD.person_id) OR (TG_OP <> 'DELETE' AND id = NEW.person_id);
                    END IF;
                    PERFORM users_closed_with_deletion_check(p.user_id) FROM persons p
                    WHERE p.user_id IS NOT NULL AND ((TG_OP <> 'INSERT' AND p.id = OLD.person_id) OR (TG_OP <> 'DELETE' AND p.id = NEW.person_id));
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER users_closed_with_deletion_guard AFTER INSERT OR UPDATE OF status, closed_at, account_kind ON users
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION users_closed_with_deletion_guard();
            CREATE CONSTRAINT TRIGGER persons_closed_with_deletion_guard AFTER UPDATE OF user_id ON persons
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION users_closed_with_deletion_guard();
            CREATE CONSTRAINT TRIGGER data_rights_requests_closed_with_deletion_guard AFTER INSERT OR UPDATE OR DELETE ON data_rights_requests
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION users_closed_with_deletion_guard();

            SQL);
        $counts = <<<'SQL'
            AND NOT EXISTS (SELECT 1 FROM data_rights_requests r
                                           WHERE r.person_id = m.person_id AND r.type = 'deletion' AND r.status = 'switched_off')
            SQL;
        DB::unprepared($this->lastAdultGuard($counts));
        DB::unprepared($this->switchOffGuard($counts));
    }

    /**
     * The other half of the last-adult rule: the write that switches somebody off asks it for each family they are an adult
     * of, in id order. It comes after the write, so the person counts as off.
     *
     * @param  literal-string  $counts
     * @return literal-string
     */
    private function switchOffGuard(string $counts): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION data_rights_requests_last_adult_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                group_id uuid;
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.status = 'switched_off' THEN
                    RETURN NULL;
                END IF;
                FOR group_id IN SELECT family_group_id FROM family_members
                    WHERE person_id = NEW.person_id AND left_at IS NULL AND member_role IN ('holder','adult') ORDER BY family_group_id LOOP
                    {$this->lastAdultCheck($counts)}
                END LOOP;

                RETURN NULL;
            END;
            \$\$;
            CREATE TRIGGER data_rights_requests_last_adult_guard AFTER INSERT OR UPDATE OF status ON data_rights_requests
                FOR EACH ROW WHEN (NEW.type = 'deletion' AND NEW.status = 'switched_off')
                EXECUTE FUNCTION data_rights_requests_last_adult_guard();
            SQL;
    }

    /**
     * The rule for one family (group_id), written once for both guards.
     *
     * @param  literal-string  $counts
     * @return literal-string
     */
    private function lastAdultCheck(string $counts): string
    {
        return <<<SQL
            -- Serialise member changes of one group. A real (no-op) UPDATE, not only a lock: at REPEATABLE
                    -- READ a concurrent change of the same group then raises a serialization error.
                    UPDATE family_groups SET updated_at = updated_at WHERE id = group_id;
                    IF EXISTS (SELECT 1 FROM family_members
                               WHERE family_group_id = group_id AND left_at IS NULL AND member_role = 'dependant')
                       AND NOT EXISTS (SELECT 1 FROM family_members m
                               WHERE m.family_group_id = group_id AND m.left_at IS NULL AND m.member_role IN ('holder','adult')
                               {$counts}) THEN
                        RAISE EXCEPTION 'family group % would keep active dependants with no active adult (last-adult rule)', group_id
                            USING ERRCODE = 'check_violation';
                    END IF;
            SQL;
    }

    /**
     * The function body of 003010 with its member limit, and one more condition on an adult who counts (decision 12).
     * down() writes it with no condition: the body of 003010.
     *
     * @param  literal-string  $counts
     * @return literal-string
     */
    private function lastAdultGuard(string $counts): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION family_members_last_adult_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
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
                    {$this->lastAdultCheck($counts)}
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
            \$\$;
            SQL;
    }

    public function down(): void
    {
        // The triggers go first: PostgreSQL refuses an ALTER TABLE while the UPDATEs below have checks waiting (55006).
        // Every account that waited is open again: that is the harmless direction. A finished deletion stays finished.
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS data_rights_requests_last_adult_guard ON data_rights_requests;
            DROP FUNCTION IF EXISTS data_rights_requests_last_adult_guard();
            DROP TRIGGER IF EXISTS data_rights_requests_closed_with_deletion_guard ON data_rights_requests;
            DROP TRIGGER IF EXISTS persons_closed_with_deletion_guard ON persons;
            DROP TRIGGER IF EXISTS users_closed_with_deletion_guard ON users;
            DROP FUNCTION IF EXISTS users_closed_with_deletion_guard();
            DROP FUNCTION IF EXISTS users_closed_with_deletion_check(uuid);
            DROP TRIGGER IF EXISTS data_rights_requests_transition_guard ON data_rights_requests;

            UPDATE data_rights_requests SET status = 'in_progress', accepted_by = NULL, switched_off_at = NULL, erase_after = NULL,
                last_notice_at = NULL, last_notice_to = NULL, stopped_at = NULL, stopped_by = NULL WHERE status = 'switched_off';
            UPDATE users SET closed_at = NULL, status = CASE WHEN status = 'closed' THEN 'active' ELSE status END
                WHERE account_kind = 'patient' AND status <> 'erased' AND closed_at IS NOT NULL;

            ALTER TABLE users DROP CONSTRAINT IF EXISTS users_status_closed_at_check;
            ALTER TABLE data_rights_requests
                DROP CONSTRAINT IF EXISTS data_rights_requests_two_people_check,
                DROP CONSTRAINT IF EXISTS data_rights_requests_last_notice_check,
                DROP CONSTRAINT IF EXISTS data_rights_requests_stopped_by_check,
                DROP CONSTRAINT IF EXISTS data_rights_requests_stopped_check,
                DROP CONSTRAINT IF EXISTS data_rights_requests_wait_columns_check,
                DROP CONSTRAINT IF EXISTS data_rights_requests_switched_off_check,
                DROP CONSTRAINT data_rights_requests_status_check,
                ADD CONSTRAINT data_rights_requests_status_check CHECK (status IN
                    ('received','in_progress','waiting_patient','done','refused','cancelled'));
            DROP INDEX IF EXISTS data_rights_requests_erase_after_index;
            DROP INDEX IF EXISTS data_rights_requests_accepted_by_index;
            DROP INDEX IF EXISTS data_rights_requests_open_unique;
            ALTER TABLE data_rights_requests
                DROP COLUMN IF EXISTS stopped_by, DROP COLUMN IF EXISTS stopped_at, DROP COLUMN IF EXISTS last_notice_to,
                DROP COLUMN IF EXISTS last_notice_at, DROP COLUMN IF EXISTS erase_after, DROP COLUMN IF EXISTS switched_off_at,
                DROP COLUMN IF EXISTS accepted_by;
            CREATE UNIQUE INDEX data_rights_requests_open_unique ON data_rights_requests (person_id, type)
                WHERE status IN ('received','in_progress','waiting_patient') AND type IN ('export','deletion');

            -- The guard of 003060, word for word.
            CREATE OR REPLACE FUNCTION data_rights_requests_transition_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                closed text[] := ARRAY['done','refused','cancelled'];
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF OLD.status = ANY (closed) THEN
                        IF (to_jsonb(NEW) - ARRAY['details_enc','updated_at']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['details_enc','updated_at'])
                           OR (NEW.details_enc IS DISTINCT FROM OLD.details_enc AND NEW.details_enc IS NOT NULL) THEN
                            RAISE EXCEPTION 'data rights request % is % and cannot change (data_rights_requests_transition_guard)', OLD.id, OLD.status
                                USING ERRCODE = 'restrict_violation';
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'received' AND NEW.status IN ('in_progress','cancelled'))
                        OR (OLD.status = 'in_progress' AND NEW.status IN ('waiting_patient','done','refused','cancelled'))
                        OR (OLD.status = 'waiting_patient' AND NEW.status IN ('in_progress','cancelled'))) THEN
                        RAISE EXCEPTION 'data rights request % cannot go from % to % (data_rights_requests_transition_guard)', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                IF NEW.status = ANY (closed) AND NEW.closed_at IS NULL THEN
                    NEW.closed_at := now();
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER data_rights_requests_transition_guard BEFORE INSERT OR UPDATE ON data_rights_requests
                FOR EACH ROW EXECUTE FUNCTION data_rights_requests_transition_guard();
            SQL);
        DB::unprepared($this->lastAdultGuard(''));
    }
};
