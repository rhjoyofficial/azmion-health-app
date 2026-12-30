<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What is in a medicine, and what is never prescribed by telemedicine (plan-WP-17, "Database first", decisions 4, 10, 13, 15 to 17).
 *
 * - `ingredients`: one row per content. `never_remote` = never by telemedicine. ONE person puts a name on that list, at once; it
 *   comes off only with the yes of a SECOND person. A name that contains a forbidden name ("codeine sulphate") is refused as a free
 *   content, and a name can be forbidden only when no other content that holds it is still free: its salts go first.
 * - `ingredient_names`: other names (salts, spellings) of ONE content. A name is a content or another name, never both.
 * - `ingredient_decisions`: the questions and their answers. Who asks never answers, not with a second login either
 *   (users_same_person). One yes serves one change, for ever (`used_at`).
 * - `medicine_ingredients`: what a medicine holds; closed once (`contents_closed_at`), then never changed. A medicine never changes
 *   either: a correction is a new row, so an old prescription never points at other words.
 * - `medicine_batch_members`: which medicines a list has. An unchanged medicine keeps its row and stands in both lists.
 * - `ingredient_groups`: "amoxicillin belongs to the penicillins"; empty until the medical lead fills it.
 * - `medicine_interactions`: two people for every real pair, in and out. A pair never changes; it is ended and written anew.
 *
 * The names of the law come from database/data/never-remote.php. Sample medicines get their contents from their generic name; real
 * medicines stop this migration, because their contents need two people.
 *
 * rx_phrases() is PL/pgSQL on purpose: as plain SQL the planner takes it apart, loses ROWS and reads the whole list for each word.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::WORDS);
        DB::unprepared(self::CONTENTS);
        $this->namesOfTheLaw();
        DB::unprepared(self::GUARDS);
        DB::unprepared(self::MEDICINES);
        DB::unprepared(self::FILL);
        DB::unprepared(self::MEDICINE_GUARDS);
        DB::unprepared(self::PAIRS);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::DOWN);
    }

    /** Before the guards: the table is new, so nothing free can hold a forbidden name yet. */
    private function namesOfTheLaw(): void
    {
        /** @var array{law: string, items: list<array{class: string, item: int, group: string, names: array<string, list<string>>}>, later: list<array{name: string, also: list<string>, group: string, source: string}>} $list */
        $list = require database_path('data/never-remote.php');

        $add = static function (string $name, array $also, string $group, string $source): void {
            $id = DB::table('ingredients')->insertGetId(['name' => $name, 'never_remote' => true, 'never_remote_source' => $source, 'law_group' => $group]);
            DB::table('ingredient_names')->insert(array_map(static fn (string $other): array => ['name' => $other, 'ingredient_id' => $id], $also));
        };
        foreach ($list['items'] as $item) {
            foreach ($item['names'] as $name => $also) {
                // An array key like "123" would be a number; no name of the law is one.
                $add((string) $name, $also, $item['group'], "{$list['law']}, class {$item['class']}, item {$item['item']}");
            }
        }
        foreach ($list['later'] as $later) {
            $add($later['name'], $later['also'], $later['group'], $later['source']);
        }
    }

    private const string WORDS = <<<'SQL'
        -- "DIAZEPAM5MG" and "Diazepam 5 mg" are the same words: small letters, numbers cut off, signs are blanks.
        CREATE OR REPLACE FUNCTION rx_plain(t text) RETURNS text LANGUAGE sql IMMUTABLE AS $$
            SELECT btrim(regexp_replace(regexp_replace(regexp_replace(lower(t),
                '([a-z])([0-9])', '\1 \2', 'g'), '([0-9])([a-z])', '\1 \2', 'g'), '[^[:alnum:]]+', ' ', 'g'))
        $$;

        -- Every group of whole words of a text, up to ten words long.
        CREATE OR REPLACE FUNCTION rx_phrases(t text) RETURNS SETOF text LANGUAGE plpgsql IMMUTABLE ROWS 10 AS $$
        DECLARE
            w text[] := string_to_array(rx_plain(t), ' ');
        BEGIN
            RETURN QUERY SELECT DISTINCT array_to_string(w[a:b], ' ')
                FROM generate_series(1, cardinality(w)) a, generate_series(a, least(cardinality(w), a + 9)) b;
        END;
        $$;

        -- Does the text hold this name as whole words?
        CREATE OR REPLACE FUNCTION rx_holds(t text, part text) RETURNS boolean LANGUAGE sql IMMUTABLE AS $$
            SELECT position(' ' || rx_plain(part) || ' ' IN ' ' || rx_plain(t) || ' ') > 0
        $$;
        SQL;

    private const string CONTENTS = <<<'SQL'
        CREATE TABLE ingredients (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            name text NOT NULL,
            never_remote boolean NOT NULL DEFAULT false,
            never_remote_source text NULL,
            law_group text NULL,
            decision_id uuid NULL,
            is_sample boolean NOT NULL DEFAULT false,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT ingredients_name_unique UNIQUE (name),
            CONSTRAINT ingredients_decision_unique UNIQUE (decision_id),
            CONSTRAINT ingredients_name_check CHECK (
                name = lower(btrim(name)) AND name <> '' AND name !~ '\s{2,}' AND name !~ '[+/,]' AND name !~ '\sand\s'),
            CONSTRAINT ingredients_never_remote_check CHECK (never_remote = (never_remote_source IS NOT NULL)),
            CONSTRAINT ingredients_law_group_check CHECK (law_group IN ('narcotic_or_psychotropic','chemical','under_a_condition'))
        );
        -- Q10: what a typed brand names.
        CREATE INDEX ingredients_name_plain_index ON ingredients (rx_plain(name));
        -- Q: contents as the doctor types.
        CREATE INDEX ingredients_name_trgm_index ON ingredients USING gin (name gin_trgm_ops);

        CREATE TABLE ingredient_decisions (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            kind text NOT NULL,
            name text NULL,
            ingredient_id uuid NULL,
            group_name text NULL,
            -- A new harmless content whose name holds a forbidden one: only with these words before the second person.
            holds_forbidden_name boolean NOT NULL DEFAULT false,
            reason text NOT NULL,
            source text NOT NULL,
            asked_by uuid NOT NULL,
            asked_at timestamptz(6) NOT NULL DEFAULT now(),
            decided_by uuid NULL,
            decided_at timestamptz(6) NULL,
            answer text NULL,
            used_at timestamptz(6) NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT ingredient_decisions_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_decisions_asked_by_foreign FOREIGN KEY (asked_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_decisions_decided_by_foreign FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_decisions_kind_check CHECK (kind IN ('new_content','other_name','take_off','group_add','group_end')),
            CONSTRAINT ingredient_decisions_shape_check CHECK (CASE kind
                WHEN 'new_content' THEN name IS NOT NULL AND ingredient_id IS NULL AND group_name IS NULL
                WHEN 'other_name' THEN name IS NOT NULL AND ingredient_id IS NOT NULL AND group_name IS NULL
                WHEN 'take_off' THEN name IS NULL AND ingredient_id IS NOT NULL AND group_name IS NULL
                ELSE name IS NULL AND ingredient_id IS NOT NULL AND group_name IS NOT NULL END),
            CONSTRAINT ingredient_decisions_words_check CHECK (btrim(reason) <> '' AND btrim(source) <> ''),
            CONSTRAINT ingredient_decisions_answer_check CHECK (
                num_nulls(decided_by, decided_at, answer) IN (0, 3) AND (answer IS NULL OR answer IN ('yes','no'))),
            CONSTRAINT ingredient_decisions_used_check CHECK (used_at IS NULL OR (answer IS NOT NULL AND answer = 'yes')),
            CONSTRAINT ingredient_decisions_two_people_check CHECK (decided_by IS NULL OR decided_by <> asked_by)
        );
        -- Q: the open questions, the oldest first.
        CREATE INDEX ingredient_decisions_open_index ON ingredient_decisions (asked_at) WHERE answer IS NULL;
        CREATE INDEX ingredient_decisions_ingredient_id_index ON ingredient_decisions (ingredient_id);
        CREATE INDEX ingredient_decisions_asked_by_index ON ingredient_decisions (asked_by);
        CREATE INDEX ingredient_decisions_decided_by_index ON ingredient_decisions (decided_by);
        ALTER TABLE ingredients ADD CONSTRAINT ingredients_decision_id_foreign FOREIGN KEY (decision_id)
            REFERENCES ingredient_decisions (id) ON DELETE RESTRICT;

        CREATE TABLE ingredient_names (
            name text NOT NULL PRIMARY KEY,
            ingredient_id uuid NOT NULL,
            decision_id uuid NULL,
            is_sample boolean NOT NULL DEFAULT false,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT ingredient_names_decision_unique UNIQUE (decision_id),
            CONSTRAINT ingredient_names_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_names_decision_id_foreign FOREIGN KEY (decision_id) REFERENCES ingredient_decisions (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_names_name_check CHECK (
                name = lower(btrim(name)) AND name <> '' AND name !~ '\s{2,}' AND name !~ '[+/,]' AND name !~ '\sand\s')
        );
        CREATE INDEX ingredient_names_ingredient_id_index ON ingredient_names (ingredient_id);
        CREATE INDEX ingredient_names_plain_index ON ingredient_names (rx_plain(name));

        CREATE TABLE ingredient_groups (
            id uuid NOT NULL DEFAULT uuidv7() PRIMARY KEY,
            group_name text NOT NULL,
            ingredient_id uuid NOT NULL,
            source text NOT NULL,
            decision_id uuid NULL,
            end_decision_id uuid NULL,
            is_sample boolean NOT NULL DEFAULT false,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT ingredient_groups_decision_unique UNIQUE (decision_id),
            CONSTRAINT ingredient_groups_end_decision_unique UNIQUE (end_decision_id),
            CONSTRAINT ingredient_groups_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_groups_decision_id_foreign FOREIGN KEY (decision_id) REFERENCES ingredient_decisions (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_groups_end_decision_id_foreign FOREIGN KEY (end_decision_id) REFERENCES ingredient_decisions (id) ON DELETE RESTRICT,
            CONSTRAINT ingredient_groups_name_check CHECK (group_name = lower(btrim(group_name)) AND group_name <> ''),
            CONSTRAINT ingredient_groups_source_check CHECK (btrim(source) <> '')
        );
        CREATE UNIQUE INDEX ingredient_groups_live_unique ON ingredient_groups (group_name, ingredient_id) WHERE end_decision_id IS NULL;
        CREATE INDEX ingredient_groups_ingredient_id_index ON ingredient_groups (ingredient_id);
        SQL;

    private const string GUARDS = <<<'SQL'
        -- Uses up one yes: the right question, answered yes, never used. A used one is refused whatever has happened in between.
        CREATE OR REPLACE FUNCTION ingredient_decided(d uuid, k text, n text, i uuid, g text) RETURNS ingredient_decisions
        LANGUAGE plpgsql AS $$
        DECLARE
            r ingredient_decisions;
        BEGIN
            SELECT * INTO r FROM ingredient_decisions WHERE id = d;
            IF NOT FOUND OR r.answer IS DISTINCT FROM 'yes' OR r.kind <> k OR r.name IS DISTINCT FROM n
               OR r.ingredient_id IS DISTINCT FROM i OR r.group_name IS DISTINCT FROM g THEN
                RAISE EXCEPTION 'contents: this needs the yes of a second person (% "%")', k, coalesce(n, g, i::text)
                    USING ERRCODE = 'restrict_violation';
            END IF;
            UPDATE ingredient_decisions SET used_at = clock_timestamp() WHERE id = d AND used_at IS NULL;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'contents: this yes was used already (% "%")', k, coalesce(n, g, i::text)
                    USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN r;
        END;
        $$;

        CREATE OR REPLACE FUNCTION ingredient_decisions_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF NEW.answer IS NOT NULL OR NEW.used_at IS NOT NULL THEN
                    RAISE EXCEPTION 'contents: a question is born without an answer' USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END IF;
            -- The one change after a yes: it is used up, once.
            IF TG_OP = 'UPDATE' AND OLD.answer = 'yes' AND OLD.used_at IS NULL AND NEW.used_at IS NOT NULL
               AND (to_jsonb(NEW) - 'used_at' - 'updated_at') = (to_jsonb(OLD) - 'used_at' - 'updated_at') THEN
                RETURN NEW;
            END IF;
            IF TG_OP = 'DELETE' OR OLD.answer IS NOT NULL THEN
                RAISE EXCEPTION 'contents: a question is never deleted and its answer never changes' USING ERRCODE = 'restrict_violation';
            END IF;
            IF (to_jsonb(NEW) - 'decided_by' - 'decided_at' - 'answer' - 'updated_at')
               IS DISTINCT FROM (to_jsonb(OLD) - 'decided_by' - 'decided_at' - 'answer' - 'updated_at') THEN
                RAISE EXCEPTION 'contents: only the answer is written' USING ERRCODE = 'restrict_violation';
            END IF;
            IF NEW.decided_by IS NOT NULL AND NEW.decided_by <> NEW.asked_by AND users_same_person(NEW.asked_by, NEW.decided_by) THEN
                RAISE EXCEPTION 'contents: another login of the same person is no second person' USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER ingredient_decisions_guard BEFORE INSERT OR UPDATE OR DELETE ON ingredient_decisions
            FOR EACH ROW EXECUTE FUNCTION ingredient_decisions_guard();
        CREATE TRIGGER ingredient_decisions_no_truncate BEFORE TRUNCATE ON ingredient_decisions
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        -- The first forbidden name that stands in a text as whole words, or NULL.
        CREATE OR REPLACE FUNCTION rx_forbidden_in(t text) RETURNS text LANGUAGE sql STABLE AS $$
            SELECT f.name FROM rx_phrases(t) AS ph(phrase)
                JOIN LATERAL (
                    SELECT i.name FROM ingredients i WHERE rx_plain(i.name) = ph.phrase AND i.never_remote
                    UNION ALL
                    SELECT n.name FROM ingredient_names n JOIN ingredients i ON i.id = n.ingredient_id
                        WHERE rx_plain(n.name) = ph.phrase AND i.never_remote
                ) f ON true
                ORDER BY f.name LIMIT 1
        $$;

        -- The first free content that holds this name, itself or by another name, or NULL.
        CREATE OR REPLACE FUNCTION rx_free_holder_of(n text, except_id uuid) RETURNS text LANGUAGE sql STABLE AS $$
            SELECT i.name FROM ingredients i LEFT JOIN ingredient_names o ON o.ingredient_id = i.id
                WHERE NOT i.never_remote AND i.id IS DISTINCT FROM except_id AND (rx_holds(i.name, n) OR rx_holds(o.name, n))
                ORDER BY i.name LIMIT 1
        $$;

        CREATE OR REPLACE FUNCTION ingredients_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            hit text;
            word text;
            d ingredient_decisions;
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF NOT OLD.is_sample THEN
                    RAISE EXCEPTION 'content %: never deleted', OLD.name USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END IF;
            -- A signature locks its contents and never this lock, so it waits only for a change of its own contents.
            IF TG_OP = 'INSERT' OR (NEW.id, NEW.name, NEW.is_sample, NEW.never_remote) IS DISTINCT FROM (OLD.id, OLD.name, OLD.is_sample, OLD.never_remote) THEN
                PERFORM pg_advisory_xact_lock(hashtext('ingredient_words'));
            END IF;

            IF NEW.never_remote AND (TG_OP = 'INSERT' OR NOT OLD.never_remote) THEN
                FOR word IN SELECT NEW.name UNION ALL SELECT n.name FROM ingredient_names n WHERE n.ingredient_id = NEW.id LOOP
                    hit := rx_free_holder_of(word, NEW.id);
                    IF hit IS NOT NULL THEN
                        RAISE EXCEPTION 'content %: % holds this name and is still free, put it on the list first', NEW.name, hit
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END LOOP;
            END IF;

            IF TG_OP = 'INSERT' THEN
                IF EXISTS (SELECT 1 FROM ingredient_names WHERE name = NEW.name) THEN
                    RAISE EXCEPTION 'content %: this is another name of a content we have', NEW.name USING ERRCODE = 'unique_violation';
                END IF;
                IF NOT NEW.never_remote THEN
                    IF NOT NEW.is_sample THEN
                        d := ingredient_decided(NEW.decision_id, 'new_content', NEW.name, NULL, NULL);
                    END IF;
                    hit := rx_forbidden_in(NEW.name);
                    IF hit IS NOT NULL AND NOT coalesce(d.holds_forbidden_name, false) THEN
                        RAISE EXCEPTION 'content %: holds the forbidden name %', NEW.name, hit USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END IF;

            IF (NEW.id, NEW.name, NEW.is_sample) IS DISTINCT FROM (OLD.id, OLD.name, OLD.is_sample) THEN
                RAISE EXCEPTION 'content %: the name never changes', OLD.name USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.never_remote AND NOT NEW.never_remote THEN
                PERFORM ingredient_decided(NEW.decision_id, 'take_off', NULL, NEW.id, NULL);
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER ingredients_guard BEFORE INSERT OR UPDATE OR DELETE ON ingredients
            FOR EACH ROW EXECUTE FUNCTION ingredients_guard();
        CREATE TRIGGER ingredients_no_truncate BEFORE TRUNCATE ON ingredients
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        CREATE OR REPLACE FUNCTION ingredient_names_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            base ingredients;
            hit text;
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF NOT OLD.is_sample THEN
                    RAISE EXCEPTION 'name %: never deleted', OLD.name USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            ELSIF TG_OP = 'UPDATE' THEN
                RAISE EXCEPTION 'name %: never changes', OLD.name USING ERRCODE = 'restrict_violation';
            END IF;
            PERFORM pg_advisory_xact_lock(hashtext('ingredient_words'));
            IF EXISTS (SELECT 1 FROM ingredients WHERE name = NEW.name) THEN
                RAISE EXCEPTION 'name %: is a content itself', NEW.name USING ERRCODE = 'unique_violation';
            END IF;
            SELECT * INTO base FROM ingredients WHERE id = NEW.ingredient_id;
            IF NOT FOUND THEN
                RETURN NEW; -- the foreign key reports it
            END IF;
            IF base.never_remote THEN
                -- One more name of something forbidden: one person, like putting it on the list.
                hit := rx_free_holder_of(NEW.name, NEW.ingredient_id);
                IF hit IS NOT NULL THEN
                    RAISE EXCEPTION 'name %: % holds it and is still free, put it on the list first', NEW.name, hit
                        USING ERRCODE = 'restrict_violation';
                END IF;
            ELSE
                hit := rx_forbidden_in(NEW.name);
                IF hit IS NOT NULL THEN
                    RAISE EXCEPTION 'name %: holds the forbidden name %', NEW.name, hit USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT (base.is_sample AND NEW.is_sample) THEN
                    PERFORM ingredient_decided(NEW.decision_id, 'other_name', NEW.name, NEW.ingredient_id, NULL);
                END IF;
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER ingredient_names_guard BEFORE INSERT OR UPDATE OR DELETE ON ingredient_names
            FOR EACH ROW EXECUTE FUNCTION ingredient_names_guard();
        CREATE TRIGGER ingredient_names_no_truncate BEFORE TRUNCATE ON ingredient_names
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        CREATE OR REPLACE FUNCTION ingredient_groups_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF NOT OLD.is_sample THEN
                    RAISE EXCEPTION 'group %: a member is ended, not deleted', OLD.group_name USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            ELSIF TG_OP = 'INSERT' THEN
                IF NEW.end_decision_id IS NOT NULL THEN
                    RAISE EXCEPTION 'group %: a member is born alive', NEW.group_name USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT NEW.is_sample THEN
                    PERFORM ingredient_decided(NEW.decision_id, 'group_add', NULL, NEW.ingredient_id, NEW.group_name);
                END IF;
                RETURN NEW;
            END IF;
            IF (to_jsonb(NEW) - 'end_decision_id' - 'updated_at') IS DISTINCT FROM (to_jsonb(OLD) - 'end_decision_id' - 'updated_at')
               OR (OLD.end_decision_id IS NOT NULL AND NEW.end_decision_id IS DISTINCT FROM OLD.end_decision_id) THEN
                RAISE EXCEPTION 'group %: a member never changes, it is ended', OLD.group_name USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.end_decision_id IS NULL AND NEW.end_decision_id IS NOT NULL THEN
                PERFORM ingredient_decided(NEW.end_decision_id, 'group_end', NULL, NEW.ingredient_id, NEW.group_name);
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER ingredient_groups_guard BEFORE INSERT OR UPDATE OR DELETE ON ingredient_groups
            FOR EACH ROW EXECUTE FUNCTION ingredient_groups_guard();
        CREATE TRIGGER ingredient_groups_no_truncate BEFORE TRUNCATE ON ingredient_groups
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
        SQL;

    private const string MEDICINES = <<<'SQL'
        ALTER TABLE medicines ADD COLUMN contents_closed_at timestamptz(6) NULL;
        CREATE INDEX medicines_brand_plain_index ON medicines (rx_plain(brand_name));

        CREATE TABLE medicine_ingredients (
            medicine_id uuid NOT NULL,
            ingredient_id uuid NOT NULL,
            strength text NULL,
            PRIMARY KEY (medicine_id, ingredient_id),
            CONSTRAINT medicine_ingredients_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE CASCADE,
            CONSTRAINT medicine_ingredients_ingredient_id_foreign FOREIGN KEY (ingredient_id) REFERENCES ingredients (id) ON DELETE RESTRICT
        );
        CREATE INDEX medicine_ingredients_ingredient_id_index ON medicine_ingredients (ingredient_id);

        CREATE TABLE medicine_batch_members (
            batch_id uuid NOT NULL,
            medicine_id uuid NOT NULL,
            PRIMARY KEY (batch_id, medicine_id),
            CONSTRAINT medicine_batch_members_batch_id_foreign FOREIGN KEY (batch_id) REFERENCES medicine_import_batches (id) ON DELETE RESTRICT,
            CONSTRAINT medicine_batch_members_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE CASCADE
        );
        CREATE INDEX medicine_batch_members_medicine_id_index ON medicine_batch_members (medicine_id);
        SQL;

    private const string FILL = <<<'SQL'
        DO $do$
        DECLARE
            bad text;
        BEGIN
            SELECT string_agg(DISTINCT generic_name, '; ') INTO bad FROM medicines WHERE generic_name ~ '[+/,]' OR generic_name ~* '\sand\s';
            IF bad IS NOT NULL THEN
                RAISE EXCEPTION 'these medicines name several contents in one text, import them anew: %', bad;
            END IF;
            SELECT string_agg(DISTINCT generic_name, '; ') INTO bad FROM medicines WHERE NOT is_sample;
            IF bad IS NOT NULL THEN
                RAISE EXCEPTION 'real medicines are here already, their contents need two people, import them anew: %', left(bad, 200);
            END IF;
        END;
        $do$;

        INSERT INTO ingredients (name, is_sample) SELECT DISTINCT lower(btrim(m.generic_name)), true FROM medicines m
            WHERE NOT EXISTS (SELECT 1 FROM ingredients i WHERE i.name = lower(btrim(m.generic_name)))
              AND NOT EXISTS (SELECT 1 FROM ingredient_names n WHERE n.name = lower(btrim(m.generic_name)));
        INSERT INTO medicine_ingredients (medicine_id, ingredient_id, strength)
            SELECT m.id, coalesce(i.id, n.ingredient_id), m.strength FROM medicines m
                LEFT JOIN ingredients i ON i.name = lower(btrim(m.generic_name))
                LEFT JOIN ingredient_names n ON n.name = lower(btrim(m.generic_name));
        INSERT INTO medicine_batch_members (batch_id, medicine_id) SELECT import_batch_id, id FROM medicines;
        UPDATE medicines SET contents_closed_at = now();
        SQL;

    private const string MEDICINE_GUARDS = <<<'SQL'
        CREATE OR REPLACE FUNCTION medicines_identity_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF NOT OLD.is_sample THEN
                    RAISE EXCEPTION 'medicine %: never deleted', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            ELSIF TG_OP = 'INSERT' THEN
                IF NEW.contents_closed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'medicine %: born with open contents', NEW.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END IF;
            IF (to_jsonb(NEW) - 'is_active' - 'contents_closed_at' - 'updated_at')
               IS DISTINCT FROM (to_jsonb(OLD) - 'is_active' - 'contents_closed_at' - 'updated_at')
               OR (OLD.contents_closed_at IS NOT NULL AND NEW.contents_closed_at IS DISTINCT FROM OLD.contents_closed_at) THEN
                RAISE EXCEPTION 'medicine %: a medicine of the list never changes, a correction is a new row', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.contents_closed_at IS NULL AND NEW.contents_closed_at IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM medicine_ingredients WHERE medicine_id = NEW.id) THEN
                RAISE EXCEPTION 'medicine %: has no contents', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER medicines_identity_guard BEFORE INSERT OR UPDATE OR DELETE ON medicines
            FOR EACH ROW EXECUTE FUNCTION medicines_identity_guard();

        CREATE OR REPLACE FUNCTION medicine_ingredients_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            closed timestamptz;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                -- A no-op UPDATE, not a lock: a closing in the same second is waited for and then seen.
                UPDATE medicines SET updated_at = updated_at WHERE id = NEW.medicine_id RETURNING contents_closed_at INTO closed;
                IF closed IS NOT NULL THEN
                    RAISE EXCEPTION 'medicine %: its contents never change, a correction is a new medicine', NEW.medicine_id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END IF;
            IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM medicines WHERE id = OLD.medicine_id) THEN
                RETURN OLD; -- the CASCADE of a sample medicine
            END IF;
            RAISE EXCEPTION 'medicine %: its contents never change, a correction is a new medicine', OLD.medicine_id
                USING ERRCODE = 'restrict_violation';
        END;
        $$;
        CREATE TRIGGER medicine_ingredients_guard BEFORE INSERT OR UPDATE OR DELETE ON medicine_ingredients
            FOR EACH ROW EXECUTE FUNCTION medicine_ingredients_guard();
        CREATE TRIGGER medicine_ingredients_no_truncate BEFORE TRUNCATE ON medicine_ingredients
            FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

        -- A list goes live only when no rule in force names a medicine that it does not have.
        CREATE OR REPLACE FUNCTION medicine_batches_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        DECLARE
            lost text;
        BEGIN
            IF NEW.status = 'active' AND OLD.status <> 'active' THEN
                SELECT string_agg(m.brand_name, '; ' ORDER BY m.brand_name) INTO lost FROM medicine_rules r
                    JOIN rule_sets s ON s.id = r.rule_set_id AND s.status = 'active'
                    JOIN medicines m ON m.id = r.medicine_id
                    WHERE NOT EXISTS (SELECT 1 FROM medicine_batch_members b WHERE b.batch_id = NEW.id AND b.medicine_id = r.medicine_id);
                IF lost IS NOT NULL THEN
                    RAISE EXCEPTION 'batch %: rules in force name medicines that would go: %', NEW.id, lost USING ERRCODE = 'restrict_violation';
                END IF;
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER medicine_batches_guard BEFORE UPDATE OF status ON medicine_import_batches
            FOR EACH ROW EXECUTE FUNCTION medicine_batches_guard();
        SQL;

    private const string PAIRS = <<<'SQL'
        ALTER TABLE medicine_interactions
            ADD COLUMN entered_by uuid NULL,
            ADD COLUMN confirmed_by uuid NULL,
            ADD COLUMN ended_by uuid NULL,
            ADD COLUMN end_confirmed_by uuid NULL,
            ADD CONSTRAINT medicine_interactions_entered_by_foreign FOREIGN KEY (entered_by) REFERENCES users (id) ON DELETE RESTRICT,
            ADD CONSTRAINT medicine_interactions_confirmed_by_foreign FOREIGN KEY (confirmed_by) REFERENCES users (id) ON DELETE RESTRICT,
            ADD CONSTRAINT medicine_interactions_ended_by_foreign FOREIGN KEY (ended_by) REFERENCES users (id) ON DELETE RESTRICT,
            ADD CONSTRAINT medicine_interactions_end_confirmed_by_foreign FOREIGN KEY (end_confirmed_by) REFERENCES users (id) ON DELETE RESTRICT,
            ADD CONSTRAINT medicine_interactions_two_people_check CHECK (
                is_sample OR (entered_by IS NOT NULL AND confirmed_by IS NOT NULL AND entered_by <> confirmed_by)),
            ADD CONSTRAINT medicine_interactions_end_check CHECK (
                num_nulls(ended_by, end_confirmed_by) = 2
                OR (num_nulls(ended_by, end_confirmed_by) = 0 AND ended_by <> end_confirmed_by)),
            DROP CONSTRAINT medicine_interactions_pair_unique;
        CREATE UNIQUE INDEX medicine_interactions_live_unique ON medicine_interactions (generic_a, generic_b) WHERE ended_by IS NULL;
        -- Q: the pairs of a content, from its other side.
        CREATE INDEX medicine_interactions_generic_b_index ON medicine_interactions (generic_b) WHERE ended_by IS NULL;
        CREATE INDEX medicine_interactions_entered_by_index ON medicine_interactions (entered_by);
        CREATE INDEX medicine_interactions_confirmed_by_index ON medicine_interactions (confirmed_by);
        CREATE INDEX medicine_interactions_ended_by_index ON medicine_interactions (ended_by);
        CREATE INDEX medicine_interactions_end_confirmed_by_index ON medicine_interactions (end_confirmed_by);

        CREATE OR REPLACE FUNCTION medicine_interactions_guard() RETURNS trigger LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                IF NOT OLD.is_sample THEN
                    RAISE EXCEPTION 'pair % and %: ended by two people, never deleted', OLD.generic_a, OLD.generic_b
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            ELSIF TG_OP = 'INSERT' THEN
                IF NEW.ended_by IS NOT NULL THEN
                    RAISE EXCEPTION 'pair % and %: born alive', NEW.generic_a, NEW.generic_b USING ERRCODE = 'restrict_violation';
                END IF;
                IF NOT NEW.is_sample AND NEW.entered_by <> NEW.confirmed_by AND users_same_person(NEW.entered_by, NEW.confirmed_by) THEN
                    RAISE EXCEPTION 'pair % and %: another login of the same person is no second person', NEW.generic_a, NEW.generic_b
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END IF;
            IF OLD.ended_by IS NOT NULL OR (to_jsonb(NEW) - 'ended_by' - 'end_confirmed_by' - 'updated_at')
               IS DISTINCT FROM (to_jsonb(OLD) - 'ended_by' - 'end_confirmed_by' - 'updated_at') THEN
                RAISE EXCEPTION 'pair % and %: never changes, it is ended and written anew', OLD.generic_a, OLD.generic_b
                    USING ERRCODE = 'restrict_violation';
            END IF;
            IF NEW.ended_by <> NEW.end_confirmed_by AND users_same_person(NEW.ended_by, NEW.end_confirmed_by) THEN
                RAISE EXCEPTION 'pair % and %: another login of the same person is no second person', NEW.generic_a, NEW.generic_b
                    USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER medicine_interactions_guard BEFORE INSERT OR UPDATE OR DELETE ON medicine_interactions
            FOR EACH ROW EXECUTE FUNCTION medicine_interactions_guard();
        SQL;

    private const string DOWN = <<<'SQL'
        DO $do$
        DECLARE
            n integer;
        BEGIN
            SELECT count(*) INTO n FROM prescriptions;
            IF n > 0 THEN
                RAISE EXCEPTION 'there are % prescriptions or drafts: the way back would lose their words. Delete the drafts first; with a signed one there is no way back', n;
            END IF;
            SELECT count(*) INTO n FROM ingredient_decisions;
            IF n > 0 THEN
                RAISE EXCEPTION '% questions about contents were asked: the way back would lose who decided them', n;
            END IF;
            SELECT count(*) INTO n FROM medicine_interactions WHERE NOT is_sample;
            IF n > 0 THEN
                RAISE EXCEPTION '% pairs were entered by two people: the way back would lose their names and wake up the ended ones', n;
            END IF;
        END;
        $do$;

        DROP TRIGGER medicine_interactions_guard ON medicine_interactions;
        DROP FUNCTION medicine_interactions_guard();
        DROP INDEX medicine_interactions_live_unique, medicine_interactions_generic_b_index;
        ALTER TABLE medicine_interactions
            DROP CONSTRAINT medicine_interactions_two_people_check,
            DROP CONSTRAINT medicine_interactions_end_check,
            DROP COLUMN entered_by, DROP COLUMN confirmed_by, DROP COLUMN ended_by, DROP COLUMN end_confirmed_by,
            ADD CONSTRAINT medicine_interactions_pair_unique UNIQUE (generic_a, generic_b);

        DROP TRIGGER medicine_batches_guard ON medicine_import_batches;
        DROP FUNCTION medicine_batches_guard();
        DROP TRIGGER medicines_identity_guard ON medicines;
        DROP FUNCTION medicines_identity_guard();
        DROP TABLE medicine_batch_members;
        DROP TABLE medicine_ingredients;
        DROP FUNCTION medicine_ingredients_guard();
        DROP INDEX medicines_brand_plain_index;
        ALTER TABLE medicines DROP COLUMN contents_closed_at;

        DROP FUNCTION ingredient_decided(uuid, text, text, uuid, text);
        ALTER TABLE ingredients DROP CONSTRAINT ingredients_decision_id_foreign;
        DROP TABLE ingredient_groups, ingredient_names, ingredient_decisions, ingredients;
        DROP FUNCTION ingredient_groups_guard();
        DROP FUNCTION ingredient_names_guard();
        DROP FUNCTION ingredient_decisions_guard();
        DROP FUNCTION ingredients_guard();
        DROP FUNCTION rx_forbidden_in(text);
        DROP FUNCTION rx_free_holder_of(text, uuid);
        DROP FUNCTION rx_holds(text, text);
        DROP FUNCTION rx_phrases(text);
        DROP FUNCTION rx_plain(text);
        SQL;
};
