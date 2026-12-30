<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Discounts are put aside while a payment runs (plan-WP-14, 014000; the draft was tried on a database, 191 cases).
 *
 * - `token_holds`: the same tokens never stand on two baskets. A basket at the bank holds exactly its `tokens_spent`, a settled one has
 *   spent exactly that, every other one holds nothing (asked at COMMIT). What is gone of a lot is the sum of its spent holds, also after
 *   its last day, and a lot does not end while a part of it is put aside.
 * - `coupon_redemptions.reversed_as`: a use is put aside with the attempt. `let_go`: the attempt came to nothing. `returned`: everything
 *   that the coupon gave came back. One live use for each basket. At COMMIT an open, ended or cancelled basket has no live use.
 * - `coupons_terms_guard`: the terms of a coupon that somebody has used, or was asked to agree to, do not change.
 * - `checkouts.perk_tier_id`: which shop step gave the discount. The database works out that it gives no more than the step allows.
 * - Nobody pays with a coupon or with tokens at themselves: a doctor and a patient login on one phone are one person.
 *
 * `perks_setting()` reads a setting of whole numbers as the guards need it: the newest change in force, else the default. A key that is
 * missing stops the write. The guards believe no ceiling that a program writes down.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Events of rows that this transaction made would block the ALTER TABLEs.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        // Nothing could spend tokens before this step. A lot that has shrunk without a hold would never add up again.
        if (DB::table('token_lots')->whereNull('expired_tokens')->whereColumn('remaining', '<', 'amount')->exists()) {
            throw new RuntimeException('There are token lots that were spent without a hold: look at them first.');
        }
        DB::unprepared(self::RULES);
        DB::unprepared(self::HOLDS);
        DB::unprepared(self::USES);
        DB::unprepared(self::TIER);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::TAKE_AWAY);
        DB::unprepared(self::BUILT_BEFORE);
    }

    private const string RULES = <<<'SQL'
        CREATE OR REPLACE FUNCTION perks_setting(p_key text) RETURNS bigint
        LANGUAGE plpgsql STABLE AS $$
        DECLARE
            v jsonb;
        BEGIN
            SELECT c.new_value INTO v FROM setting_changes c
             WHERE c.key = p_key AND c.scope_type = 'global' AND c.action = 'set' AND c.effective_from <= clock_timestamp()
               AND NOT EXISTS (SELECT 1 FROM setting_changes x WHERE x.cancels_change_id = c.id)
             ORDER BY c.effective_from DESC, c.version DESC LIMIT 1;
            IF v IS NULL THEN
                SELECT default_value INTO v FROM setting_definitions WHERE key = p_key;
            END IF;
            IF v IS NULL OR jsonb_typeof(v) <> 'number' THEN
                RAISE EXCEPTION 'setting % is not there', p_key USING ERRCODE = 'check_violation';
            END IF;
            RETURN (v #>> '{}')::bigint;
        END;
        $$;

        -- As the doors of the money tables (2026_12_24_013016): the reset of sample data takes the rows of a sample person who paid at the
        -- practice bank. Everybody else's stay for good.
        CREATE OR REPLACE FUNCTION perks_refuse_delete_but_sample() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
               AND EXISTS (SELECT 1 FROM checkouts c JOIN persons p ON p.id = c.person_id WHERE c.id = OLD.checkout_id AND p.is_sample)
               AND NOT EXISTS (SELECT 1 FROM payments o WHERE o.checkout_id = OLD.checkout_id AND o.gateway <> 'practice') THEN
                RETURN OLD;
            END IF;
            RAISE EXCEPTION 'table %: % refused (a perks record that holds tokens, a discount or a reward is never removed)', TG_TABLE_NAME, TG_OP
                USING ERRCODE = 'restrict_violation';
        END;
        $$;
        DROP TRIGGER coupon_redemptions_no_delete ON coupon_redemptions;
        CREATE TRIGGER coupon_redemptions_no_delete BEFORE DELETE ON coupon_redemptions
            FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete_but_sample();

        CREATE OR REPLACE FUNCTION perks_refuse_own_doctor(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        BEGIN
            IF EXISTS (SELECT 1 FROM checkouts k JOIN bookings b ON b.id = k.purpose_id JOIN doctors d ON d.id = b.doctor_id JOIN persons p ON p.id = k.person_id
                WHERE k.id = p_checkout AND k.purpose_type = 'booking'
                  AND (users_same_person(d.user_id, k.payer_user_id) OR users_same_person(d.user_id, p.user_id))) THEN
                RAISE EXCEPTION 'basket %: payer or patient is the doctor, no coupon and no tokens here', p_checkout
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;
        SQL;

    private const string HOLDS = <<<'SQL'
        CREATE TABLE token_holds (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            checkout_id uuid NOT NULL,
            lot_id uuid NOT NULL,
            tokens bigint NOT NULL,
            closed_as text NULL,
            closed_at timestamptz(6) NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT token_holds_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
            CONSTRAINT token_holds_lot_id_foreign FOREIGN KEY (lot_id) REFERENCES token_lots (id) ON DELETE RESTRICT,
            CONSTRAINT token_holds_tokens_check CHECK (tokens > 0),
            CONSTRAINT token_holds_closed_check CHECK ((closed_at IS NULL) = (closed_as IS NULL)
                AND (closed_as IS NULL OR closed_as IN ('spent','let_go')))
        );
        CREATE UNIQUE INDEX token_holds_one_live_unique ON token_holds (checkout_id, lot_id) WHERE closed_at IS NULL;
        -- Q: what is put aside of a lot.
        CREATE INDEX token_holds_live_lot_index ON token_holds (lot_id) WHERE closed_at IS NULL;
        CREATE INDEX token_holds_lot_id_index ON token_holds (lot_id);
        CREATE INDEX token_holds_checkout_id_index ON token_holds (checkout_id);
        -- Q: lots whose last day is over. token_lots_fifo_index begins with the user and cannot serve this.
        CREATE INDEX token_lots_due_index ON token_lots (expires_at) WHERE remaining > 0;

        CREATE OR REPLACE FUNCTION token_holds_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            l record;
            c record;
            v_held bigint;
        BEGIN
            IF TG_OP = 'UPDATE' THEN
                IF (NEW.id, NEW.checkout_id, NEW.lot_id, NEW.tokens) IS DISTINCT FROM (OLD.id, OLD.checkout_id, OLD.lot_id, OLD.tokens)
                   OR OLD.closed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'token hold %: it is only closed, once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.closed_as IS NOT NULL THEN
                    NEW.closed_at := now();
                END IF;
                RETURN NEW;
            END IF;
            IF NEW.closed_as IS NOT NULL OR NEW.closed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a token hold is born open' USING ERRCODE = 'check_violation';
            END IF;
            PERFORM perks_refuse_own_doctor(NEW.checkout_id);
            -- A no-op UPDATE, not only a lock: a second hold, a spend and the end of this lot wait here (repo CLAUDE.md).
            UPDATE token_lots SET updated_at = updated_at WHERE id = NEW.lot_id RETURNING user_id, remaining, expires_at INTO l;
            IF NOT FOUND THEN
                RETURN NEW; -- the foreign key reports it
            END IF;
            SELECT payer_user_id, status INTO c FROM checkouts WHERE id = NEW.checkout_id;
            IF FOUND AND (c.payer_user_id <> l.user_id OR c.status NOT IN ('open','awaiting_payment','expired')) THEN
                RAISE EXCEPTION 'token hold: lot % is not of the payer of basket %, or the basket is %', NEW.lot_id, NEW.checkout_id, c.status
                    USING ERRCODE = 'check_violation';
            END IF;
            IF l.expires_at <= now() THEN
                RAISE EXCEPTION 'token hold: lot % has ended (%)', NEW.lot_id, l.expires_at USING ERRCODE = 'check_violation';
            END IF;
            SELECT coalesce(sum(tokens), 0) INTO v_held FROM token_holds WHERE lot_id = NEW.lot_id AND closed_at IS NULL;
            IF v_held + NEW.tokens > l.remaining THEN
                RAISE EXCEPTION 'token hold: lot % has % tokens, % are put aside already, % more do not fit', NEW.lot_id, l.remaining, v_held, NEW.tokens
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER token_holds_guard BEFORE INSERT OR UPDATE ON token_holds
            FOR EACH ROW EXECUTE FUNCTION token_holds_guard();
        CREATE TRIGGER token_holds_no_delete BEFORE DELETE ON token_holds
            FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
        CREATE TRIGGER token_holds_no_truncate BEFORE TRUNCATE ON token_holds
            FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();

        CREATE OR REPLACE FUNCTION perks_assert_holds(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_live bigint;
            v_spent bigint;
        BEGIN
            SELECT status, tokens_spent INTO c FROM checkouts WHERE id = p_checkout;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT coalesce(sum(tokens) FILTER (WHERE closed_at IS NULL), 0), coalesce(sum(tokens) FILTER (WHERE closed_as = 'spent'), 0)
              INTO v_live, v_spent FROM token_holds WHERE checkout_id = p_checkout;
            IF v_live <> (CASE WHEN c.status = 'awaiting_payment' THEN c.tokens_spent ELSE 0 END)
               OR v_spent <> (CASE WHEN c.status IN ('paid','free','partially_refunded','refunded') THEN c.tokens_spent ELSE 0 END) THEN
                RAISE EXCEPTION 'basket % is % with % tokens, but % are put aside and % are spent', p_checkout, c.status, c.tokens_spent, v_live, v_spent
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;
        CREATE OR REPLACE FUNCTION token_holds_sum_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM perks_assert_holds(NEW.checkout_id);
            RETURN NULL;
        END;
        $$;
        CREATE OR REPLACE FUNCTION checkouts_holds_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM perks_assert_holds(NEW.id);
            RETURN NULL;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER token_holds_sum_check AFTER INSERT OR UPDATE ON token_holds DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION token_holds_sum_check();
        CREATE CONSTRAINT TRIGGER checkouts_holds_check_insert AFTER INSERT ON checkouts DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW WHEN (NEW.tokens_spent > 0) EXECUTE FUNCTION checkouts_holds_check();
        CREATE CONSTRAINT TRIGGER checkouts_holds_check AFTER UPDATE OF status, tokens_spent ON checkouts DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW WHEN (NEW.tokens_spent > 0 OR OLD.tokens_spent > 0) EXECUTE FUNCTION checkouts_holds_check();

        CREATE OR REPLACE FUNCTION token_lots_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_entry_created timestamptz;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF NEW.remaining IS DISTINCT FROM NEW.amount THEN
                    RAISE EXCEPTION 'a token lot is born full: remaining % <> amount %', NEW.remaining, NEW.amount
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.expired_tokens IS NOT NULL OR NEW.expired_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a token lot is born unexpired' USING ERRCODE = 'check_violation';
                END IF;
                -- R1 attack a: an old entry (whose tokens were already counted) can never back a new lot.
                SELECT created_at INTO v_entry_created FROM journal_entries WHERE id = NEW.earned_entry_id;
                IF FOUND AND v_entry_created IS DISTINCT FROM now() THEN
                    RAISE EXCEPTION 'token lot: entry % was made in an earlier transaction; a lot is earned by an entry of its own transaction', NEW.earned_entry_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END IF;

            IF (NEW.id, NEW.user_id, NEW.earned_entry_id, NEW.source, NEW.source_checkout_id, NEW.shop_order_ref,
                NEW.earn_rule_id, NEW.amount, NEW.expires_at)
               IS DISTINCT FROM
               (OLD.id, OLD.user_id, OLD.earned_entry_id, OLD.source, OLD.source_checkout_id, OLD.shop_order_ref,
                OLD.earn_rule_id, OLD.amount, OLD.expires_at) THEN
                RAISE EXCEPTION 'token lot %: only remaining changes (user, entry, source, rule, amount and expiry are frozen)', OLD.id
                    USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.remaining > OLD.remaining THEN
                RAISE EXCEPTION 'token lot %: remaining only goes down (% -> %); tokens come back as a new lot', OLD.id, OLD.remaining, NEW.remaining
                    USING ERRCODE = 'check_violation';
            END IF;
            IF OLD.expired_tokens IS NOT NULL THEN
                IF (NEW.remaining, NEW.expired_tokens, NEW.expired_at) IS DISTINCT FROM (OLD.remaining, OLD.expired_tokens, OLD.expired_at) THEN
                    RAISE EXCEPTION 'token lot % expired: it is final', OLD.id USING ERRCODE = 'check_violation';
                END IF;
            ELSIF NEW.expired_tokens IS NOT NULL THEN
                IF EXISTS (SELECT 1 FROM token_holds WHERE lot_id = OLD.id AND closed_at IS NULL) THEN
                    RAISE EXCEPTION 'token lot %: a part of it is put aside for a payment, it cannot end now', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.expires_at > now() THEN
                    RAISE EXCEPTION 'token lot % expires at %: it cannot expire before then', OLD.id, OLD.expires_at
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.remaining <> 0 OR NEW.expired_tokens <> OLD.remaining THEN
                    RAISE EXCEPTION 'token lot %: expiry takes exactly what is left (% tokens) and leaves 0', OLD.id, OLD.remaining
                        USING ERRCODE = 'check_violation';
                END IF;
                NEW.expired_at := now();
            ELSIF NEW.expired_at IS NOT NULL THEN
                RAISE EXCEPTION 'token lot %: expired_at is stamped with expired_tokens', OLD.id USING ERRCODE = 'check_violation';
            ELSIF NEW.remaining < OLD.remaining AND NEW.remaining <> OLD.amount - (SELECT coalesce(sum(tokens), 0) FROM token_holds
                    WHERE lot_id = OLD.id AND closed_as = 'spent') THEN
                -- Also after its last day: what was put aside in time may be spent, nothing else.
                RAISE EXCEPTION 'token lot % (until %) shrinks only by what was put aside and is spent', OLD.id, OLD.expires_at
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;

    private const string USES = <<<'SQL'
        ALTER TABLE coupon_redemptions ADD COLUMN reversed_as text NULL,
            DROP CONSTRAINT coupon_redemptions_coupon_checkout_unique;
        UPDATE coupon_redemptions SET reversed_as = 'let_go' WHERE reversed_at IS NOT NULL;
        SET CONSTRAINTS ALL IMMEDIATE;
        ALTER TABLE coupon_redemptions ADD CONSTRAINT coupon_redemptions_reversed_as_check CHECK (
            (reversed_at IS NULL) = (reversed_as IS NULL) AND (reversed_as IS NULL OR reversed_as IN ('let_go','returned')));
        CREATE UNIQUE INDEX coupon_redemptions_one_live_per_checkout_unique ON coupon_redemptions (checkout_id) WHERE reversed_at IS NULL;
        DROP TRIGGER checkouts_reversed_coupon_guard ON checkouts;
        DROP FUNCTION checkouts_reversed_coupon_guard();

        CREATE OR REPLACE FUNCTION coupon_redemptions_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_status text;
            v_live bigint;
            v_live_user bigint;
        BEGIN
            IF TG_OP = 'UPDATE' THEN
                IF (NEW.coupon_id, NEW.user_id, NEW.checkout_id, NEW.discount_taka, NEW.redeemed_at, NEW.device_fingerprint_hash)
                   IS DISTINCT FROM (OLD.coupon_id, OLD.user_id, OLD.checkout_id, OLD.discount_taka, OLD.redeemed_at, OLD.device_fingerprint_hash) THEN
                    RAISE EXCEPTION 'coupon redemption %: coupon, user, checkout, discount, time and device never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.reversed_as IS NULL AND NEW.reversed_as IS NOT NULL THEN
                    NEW.reversed_at := coalesce(NEW.reversed_at, now());
                END IF;
                IF OLD.reversed_at IS NOT NULL AND NEW.reversed_at IS DISTINCT FROM OLD.reversed_at THEN
                    RAISE EXCEPTION 'coupon redemption % is reversed: reversed_at is set once (a re-use is a new redemption)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- A use that is let go never paid for anything. One that was settled comes back only when the whole discount did.
                IF OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL THEN
                    UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
                    IF NEW.reversed_as = 'let_go' AND v_status IN ('paid','free','partially_refunded','refunded') THEN
                        RAISE EXCEPTION 'coupon use %: its basket is %, it comes back only when everything is given back', OLD.id, v_status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.reversed_as = 'returned' AND (SELECT coalesce(sum(coupon_taka), 0) FROM perk_returns WHERE checkout_id = NEW.checkout_id) <> OLD.discount_taka THEN
                        RAISE EXCEPTION 'coupon use %: a part of its discount still stands', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END IF;

            IF NEW.reversed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a coupon redemption is created live: reversed_at is set later'
                    USING ERRCODE = 'check_violation';
            END IF;
            NEW.redeemed_at := coalesce(NEW.redeemed_at, now());
            -- R19: a redeemed_at that is given may not lie in the future (clock time: an Action reads its clock
            -- after its transaction began, so now() would refuse every honest row).
            IF NEW.redeemed_at > clock_timestamp() THEN
                RAISE EXCEPTION 'coupon redemption: redeemed_at % is in the future', NEW.redeemed_at
                    USING ERRCODE = 'check_violation';
            END IF;
            PERFORM perks_refuse_own_doctor(NEW.checkout_id);
            -- A no-op UPDATE, not only a lock: a second redemption of this coupon waits for this transaction, and at
            -- REPEATABLE READ the later one gets a serialization error (repo CLAUDE.md).
            UPDATE coupons SET updated_at = updated_at WHERE id = NEW.coupon_id
                RETURNING code, is_active, valid_from, valid_to, max_uses, max_uses_per_user INTO c;
            IF NOT FOUND THEN
                RETURN NEW; -- the coupon FK reports it
            END IF;
            IF NOT c.is_active THEN
                RAISE EXCEPTION 'coupon % is not active', c.code USING ERRCODE = 'check_violation';
            END IF;
            -- R19: the validity window is checked against the transaction time, not the supplied value.
            IF now() < c.valid_from OR now() >= c.valid_to THEN
                RAISE EXCEPTION 'coupon % is not valid now (valid from % to %)', c.code, c.valid_from, c.valid_to
                    USING ERRCODE = 'check_violation';
            END IF;
            SELECT count(*), count(*) FILTER (WHERE user_id = NEW.user_id) INTO v_live, v_live_user
              FROM coupon_redemptions WHERE coupon_id = NEW.coupon_id AND reversed_at IS NULL;
            IF c.max_uses IS NOT NULL AND v_live + 1 > c.max_uses THEN
                RAISE EXCEPTION 'coupon % is used up: % live use(s) of at most %', c.code, v_live, c.max_uses
                    USING ERRCODE = 'check_violation';
            END IF;
            IF v_live_user + 1 > c.max_uses_per_user THEN
                RAISE EXCEPTION 'coupon %: user % already has % live use(s) of at most % per user', c.code, NEW.user_id, v_live_user, c.max_uses_per_user
                    USING ERRCODE = 'check_violation';
            END IF;
            -- The checkout row too: a change of its subtotal, purpose or discount waits for this redemption.
            UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
            IF FOUND AND v_status NOT IN ('open','awaiting_payment','expired') THEN
                RAISE EXCEPTION 'coupon %: checkout % is %, a coupon is redeemed only on an open checkout', c.code, NEW.checkout_id, v_status
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;

        -- At COMMIT: at the bank and settled = the coupon discount of the basket. Open, ended, cancelled = no live use.
        CREATE OR REPLACE FUNCTION perks_assert_coupon_sum(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_sum bigint;
            v_redemption uuid;
        BEGIN
            SELECT coupon_discount_taka, status INTO c FROM checkouts WHERE id = p_checkout;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT coalesce(sum(discount_taka), 0) INTO v_sum FROM coupon_redemptions
             WHERE checkout_id = p_checkout AND reversed_as IS DISTINCT FROM 'let_go';
            IF v_sum <> (CASE WHEN c.status IN ('open','cancelled','expired') THEN 0 ELSE c.coupon_discount_taka END) THEN
                RAISE EXCEPTION 'basket % is % with a coupon discount of % taka, but its coupon uses sum to %', p_checkout, c.status, c.coupon_discount_taka, v_sum
                    USING ERRCODE = 'check_violation';
            END IF;
            FOR v_redemption IN SELECT id FROM coupon_redemptions WHERE checkout_id = p_checkout AND reversed_as IS DISTINCT FROM 'let_go' LOOP
                PERFORM perks_assert_coupon_caps(v_redemption);
            END LOOP;
        END;
        $$;
        DROP TRIGGER coupon_redemptions_sum_check ON coupon_redemptions;
        CREATE CONSTRAINT TRIGGER coupon_redemptions_sum_check AFTER INSERT OR UPDATE OF reversed_at, reversed_as ON coupon_redemptions DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION coupon_redemptions_sum_check();
        CREATE CONSTRAINT TRIGGER checkouts_coupon_status_check AFTER UPDATE OF status ON checkouts DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW WHEN (NEW.coupon_discount_taka > 0 AND OLD.status IS DISTINCT FROM NEW.status) EXECUTE FUNCTION checkouts_coupon_sum_check();

        CREATE OR REPLACE FUNCTION coupons_terms_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF ((NEW.code, NEW.kind, NEW.value_bp, NEW.value_taka, NEW.max_discount_taka, NEW.min_spend_taka, NEW.applies_to, NEW.valid_from,
                 NEW.max_uses_per_user, NEW.created_by)
                IS DISTINCT FROM (OLD.code, OLD.kind, OLD.value_bp, OLD.value_taka, OLD.max_discount_taka, OLD.min_spend_taka, OLD.applies_to,
                 OLD.valid_from, OLD.max_uses_per_user, OLD.created_by)
                OR coalesce(NEW.max_uses, 2147483647) < coalesce(OLD.max_uses, 2147483647))
               AND (EXISTS (SELECT 1 FROM coupon_redemptions WHERE coupon_id = OLD.id)
                    OR EXISTS (SELECT 1 FROM money_approvals WHERE kind = 'coupon_cost' AND subject_id = OLD.id AND status IN ('pending','approved'))) THEN
                RAISE EXCEPTION 'coupon %: somebody has used it or was asked to agree to it, its terms do not change (only its end, more uses, and off); make a new one', OLD.code
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER coupons_terms_guard BEFORE UPDATE ON coupons
            FOR EACH ROW EXECUTE FUNCTION coupons_terms_guard();
        SQL;

    private const string TIER = <<<'SQL'
        ALTER TABLE checkouts ADD COLUMN perk_tier_id uuid NULL,
            ADD CONSTRAINT checkouts_perk_tier_id_foreign FOREIGN KEY (perk_tier_id) REFERENCES perk_tiers (id) ON DELETE RESTRICT,
            ADD CONSTRAINT checkouts_perk_tier_check CHECK (perk_discount_taka = 0 OR perk_tier_id IS NOT NULL);
        CREATE INDEX checkouts_perk_tier_id_index ON checkouts (perk_tier_id) WHERE perk_tier_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION checkouts_perk_tier_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            t record;
        BEGIN
            IF TG_OP = 'UPDATE' AND OLD.status IN ('paid','free','partially_refunded','refunded') AND NEW.perk_tier_id IS DISTINCT FROM OLD.perk_tier_id THEN
                RAISE EXCEPTION 'basket % is %: its tier does not change', OLD.id, OLD.status USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.perk_tier_id IS NULL THEN
                RETURN NEW;
            END IF;
            SELECT discount_bp, max_discount_taka, applies_to, is_active INTO t FROM perk_tiers WHERE id = NEW.perk_tier_id;
            -- Half up in whole taka, as FR-PAY-08 rounds.
            IF FOUND AND ((NOT t.is_active AND (TG_OP = 'INSERT' OR NEW.perk_tier_id IS DISTINCT FROM OLD.perk_tier_id)) OR NOT NEW.purpose_type = ANY (t.applies_to)
                OR NEW.perk_discount_taka > least((t.discount_bp::bigint * NEW.subtotal_taka + 5000) / 10000, coalesce(t.max_discount_taka, 9223372036854775807))) THEN
                RAISE EXCEPTION 'basket %: tier % does not give % taka', NEW.id, NEW.perk_tier_id, NEW.perk_discount_taka
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER checkouts_perk_tier_guard BEFORE INSERT OR UPDATE OF perk_tier_id, perk_discount_taka, subtotal_taka, purpose_type ON checkouts
            FOR EACH ROW EXECUTE FUNCTION checkouts_perk_tier_guard();
        SQL;

    /** Rows of the new kind would be read wrongly by the old rules: it counts them, says so and takes nothing away. */
    private const string TAKE_AWAY = <<<'SQL'
        DO $$
        DECLARE
            q record;
            n bigint;
            v_words text := '';
        BEGIN
            FOR q IN SELECT * FROM (VALUES
                ('token holds', $q$SELECT 1 FROM token_holds$q$),
                ('coupon uses that were let go or came back', $q$SELECT 1 FROM coupon_redemptions WHERE reversed_as IS NOT NULL$q$),
                ('baskets that took one coupon twice', $q$SELECT 1 FROM coupon_redemptions GROUP BY coupon_id, checkout_id HAVING count(*) > 1$q$),
                ('baskets with a shop tier', $q$SELECT 1 FROM checkouts WHERE perk_tier_id IS NOT NULL$q$)
            ) AS t(words, sql) LOOP
                EXECUTE 'SELECT count(*) FROM (' || q.sql || ') x' INTO n;
                IF n > 0 THEN
                    v_words := v_words || n || ' ' || q.words || '; ';
                END IF;
            END LOOP;
            IF v_words <> '' THEN
                RAISE EXCEPTION 'cannot go back: %', v_words USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        DROP TRIGGER checkouts_perk_tier_guard ON checkouts;
        DROP FUNCTION checkouts_perk_tier_guard();
        ALTER TABLE checkouts DROP COLUMN perk_tier_id;
        DROP TRIGGER coupons_terms_guard ON coupons;
        DROP FUNCTION coupons_terms_guard();
        DROP TRIGGER checkouts_coupon_status_check ON checkouts;
        DROP TRIGGER coupon_redemptions_sum_check ON coupon_redemptions;
        DROP INDEX coupon_redemptions_one_live_per_checkout_unique;
        ALTER TABLE coupon_redemptions DROP COLUMN reversed_as,
            ADD CONSTRAINT coupon_redemptions_coupon_checkout_unique UNIQUE (coupon_id, checkout_id);
        DROP TRIGGER checkouts_holds_check ON checkouts;
        DROP TRIGGER checkouts_holds_check_insert ON checkouts;
        DROP TABLE token_holds;
        DROP INDEX token_lots_due_index;
        DROP FUNCTION token_holds_guard(), token_holds_sum_check(), checkouts_holds_check(), perks_assert_holds(uuid);
        SQL;

    private const string BUILT_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION token_lots_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_entry_created timestamptz;
        BEGIN
            IF TG_OP = 'INSERT' THEN
                IF NEW.remaining IS DISTINCT FROM NEW.amount THEN
                    RAISE EXCEPTION 'a token lot is born full: remaining % <> amount %', NEW.remaining, NEW.amount
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.expired_tokens IS NOT NULL OR NEW.expired_at IS NOT NULL THEN
                    RAISE EXCEPTION 'a token lot is born unexpired' USING ERRCODE = 'check_violation';
                END IF;
                -- R1 attack a: an old entry (whose tokens were already counted) can never back a new lot.
                SELECT created_at INTO v_entry_created FROM journal_entries WHERE id = NEW.earned_entry_id;
                IF FOUND AND v_entry_created IS DISTINCT FROM now() THEN
                    RAISE EXCEPTION 'token lot: entry % was made in an earlier transaction; a lot is earned by an entry of its own transaction', NEW.earned_entry_id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END IF;

            IF (NEW.id, NEW.user_id, NEW.earned_entry_id, NEW.source, NEW.source_checkout_id, NEW.shop_order_ref,
                NEW.earn_rule_id, NEW.amount, NEW.expires_at)
               IS DISTINCT FROM
               (OLD.id, OLD.user_id, OLD.earned_entry_id, OLD.source, OLD.source_checkout_id, OLD.shop_order_ref,
                OLD.earn_rule_id, OLD.amount, OLD.expires_at) THEN
                RAISE EXCEPTION 'token lot %: only remaining changes (user, entry, source, rule, amount and expiry are frozen)', OLD.id
                    USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.remaining > OLD.remaining THEN
                RAISE EXCEPTION 'token lot %: remaining only goes down (% -> %); tokens come back as a new lot', OLD.id, OLD.remaining, NEW.remaining
                    USING ERRCODE = 'check_violation';
            END IF;
            IF OLD.expired_tokens IS NOT NULL THEN
                IF (NEW.remaining, NEW.expired_tokens, NEW.expired_at) IS DISTINCT FROM (OLD.remaining, OLD.expired_tokens, OLD.expired_at) THEN
                    RAISE EXCEPTION 'token lot % expired: it is final', OLD.id USING ERRCODE = 'check_violation';
                END IF;
            ELSIF NEW.expired_tokens IS NOT NULL THEN
                IF OLD.expires_at > now() THEN
                    RAISE EXCEPTION 'token lot % expires at %: it cannot expire before then', OLD.id, OLD.expires_at
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.remaining <> 0 OR NEW.expired_tokens <> OLD.remaining THEN
                    RAISE EXCEPTION 'token lot %: expiry takes exactly what is left (% tokens) and leaves 0', OLD.id, OLD.remaining
                        USING ERRCODE = 'check_violation';
                END IF;
                NEW.expired_at := now();
            ELSIF NEW.expired_at IS NOT NULL THEN
                RAISE EXCEPTION 'token lot %: expired_at is stamped with expired_tokens', OLD.id USING ERRCODE = 'check_violation';
            ELSIF NEW.remaining < OLD.remaining AND OLD.expires_at <= now() THEN
                -- Verifier round 1 LOW 3: once expires_at has come (transaction time, R19) the lot is never spent;
                -- only the expiry stamp above takes what is left.
                RAISE EXCEPTION 'token lot % is past its expiry (%): only the expiry takes what is left', OLD.id, OLD.expires_at
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;

        CREATE OR REPLACE FUNCTION coupon_redemptions_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_status text;
            v_live bigint;
            v_live_user bigint;
        BEGIN
            IF TG_OP = 'UPDATE' THEN
                IF (NEW.coupon_id, NEW.user_id, NEW.checkout_id, NEW.discount_taka, NEW.redeemed_at, NEW.device_fingerprint_hash)
                   IS DISTINCT FROM (OLD.coupon_id, OLD.user_id, OLD.checkout_id, OLD.discount_taka, OLD.redeemed_at, OLD.device_fingerprint_hash) THEN
                    RAISE EXCEPTION 'coupon redemption %: coupon, user, checkout, discount, time and device never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.reversed_at IS NOT NULL AND NEW.reversed_at IS DISTINCT FROM OLD.reversed_at THEN
                    RAISE EXCEPTION 'coupon redemption % is reversed: reversed_at is set once (a re-use is a new redemption)', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Verifier round 2 LOW B: a reversal frees the coupon's place, so it is tied to the checkout: only
                -- once the checkout is cancelled or expired (it never paid with this discount). The no-op UPDATE
                -- serialises with a concurrent settle of the checkout (checkouts_reversed_coupon_guard refuses the
                -- settle that comes second). A paid checkout gives its coupon back only through its refund
                -- (carried to WP-14).
                IF OLD.reversed_at IS NULL AND NEW.reversed_at IS NOT NULL THEN
                    UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
                    IF FOUND AND v_status NOT IN ('cancelled','expired') THEN
                        RAISE EXCEPTION 'coupon redemption % is reversed only once its checkout is cancelled or expired (it is %)', OLD.id, v_status
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END IF;

            IF NEW.reversed_at IS NOT NULL THEN
                RAISE EXCEPTION 'a coupon redemption is created live: reversed_at is set later'
                    USING ERRCODE = 'check_violation';
            END IF;
            -- R19: the app supplies redeemed_at; it may not lie in the future (clock time: an Action reads its clock
            -- after its transaction began, so now() would refuse every honest row).
            IF NEW.redeemed_at > clock_timestamp() THEN
                RAISE EXCEPTION 'coupon redemption: redeemed_at % is in the future', NEW.redeemed_at
                    USING ERRCODE = 'check_violation';
            END IF;
            -- A no-op UPDATE, not only a lock: a second redemption of this coupon waits for this transaction, and at
            -- REPEATABLE READ the later one gets a serialization error (repo CLAUDE.md).
            UPDATE coupons SET updated_at = updated_at WHERE id = NEW.coupon_id
                RETURNING code, is_active, valid_from, valid_to, max_uses, max_uses_per_user INTO c;
            IF NOT FOUND THEN
                RETURN NEW; -- the coupon FK reports it
            END IF;
            IF NOT c.is_active THEN
                RAISE EXCEPTION 'coupon % is not active', c.code USING ERRCODE = 'check_violation';
            END IF;
            -- R19: the validity window is checked against the transaction time, not the supplied value.
            IF now() < c.valid_from OR now() >= c.valid_to THEN
                RAISE EXCEPTION 'coupon % is not valid now (valid from % to %)', c.code, c.valid_from, c.valid_to
                    USING ERRCODE = 'check_violation';
            END IF;
            SELECT count(*), count(*) FILTER (WHERE user_id = NEW.user_id) INTO v_live, v_live_user
              FROM coupon_redemptions WHERE coupon_id = NEW.coupon_id AND reversed_at IS NULL;
            IF c.max_uses IS NOT NULL AND v_live + 1 > c.max_uses THEN
                RAISE EXCEPTION 'coupon % is used up: % live use(s) of at most %', c.code, v_live, c.max_uses
                    USING ERRCODE = 'check_violation';
            END IF;
            IF v_live_user + 1 > c.max_uses_per_user THEN
                RAISE EXCEPTION 'coupon %: user % already has % live use(s) of at most % per user', c.code, NEW.user_id, v_live_user, c.max_uses_per_user
                    USING ERRCODE = 'check_violation';
            END IF;
            -- The checkout row too: a change of its subtotal, purpose or discount waits for this redemption.
            UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING status INTO v_status;
            IF FOUND AND v_status NOT IN ('open','awaiting_payment') THEN
                RAISE EXCEPTION 'coupon %: checkout % is %, a coupon is redeemed only on an open checkout', c.code, NEW.checkout_id, v_status
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;

        CREATE OR REPLACE FUNCTION perks_assert_coupon_sum(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_discount bigint;
            v_sum bigint;
            v_redemption uuid;
        BEGIN
            SELECT coupon_discount_taka INTO v_discount FROM checkouts WHERE id = p_checkout;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT coalesce(sum(discount_taka), 0) INTO v_sum FROM coupon_redemptions WHERE checkout_id = p_checkout;
            IF v_sum <> v_discount THEN
                RAISE EXCEPTION 'checkout % has a coupon discount of % taka but its coupon redemptions sum to % taka', p_checkout, v_discount, v_sum
                    USING ERRCODE = 'check_violation';
            END IF;
            FOR v_redemption IN SELECT id FROM coupon_redemptions WHERE checkout_id = p_checkout LOOP
                PERFORM perks_assert_coupon_caps(v_redemption);
            END LOOP;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER coupon_redemptions_sum_check AFTER INSERT ON coupon_redemptions
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION coupon_redemptions_sum_check();

        CREATE OR REPLACE FUNCTION checkouts_reversed_coupon_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF EXISTS (SELECT 1 FROM coupon_redemptions WHERE checkout_id = NEW.id AND reversed_at IS NOT NULL) THEN
                RAISE EXCEPTION 'checkout % gave back its coupon use (a reversed coupon redemption): it never becomes %', NEW.id, NEW.status
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER checkouts_reversed_coupon_guard BEFORE UPDATE OF status ON checkouts
            FOR EACH ROW WHEN (NEW.status IN ('paid','free') AND OLD.status IS DISTINCT FROM NEW.status)
            EXECUTE FUNCTION checkouts_reversed_coupon_guard();
        DROP TRIGGER coupon_redemptions_no_delete ON coupon_redemptions;
        CREATE TRIGGER coupon_redemptions_no_delete BEFORE DELETE ON coupon_redemptions
            FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
        DROP FUNCTION perks_refuse_delete_but_sample(), perks_refuse_own_doctor(uuid), perks_setting(text);
        SQL;
};
