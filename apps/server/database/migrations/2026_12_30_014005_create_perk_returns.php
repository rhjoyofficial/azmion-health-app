<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * One row says what came back of our discounts (plan-WP-14, 014005).
 *
 * `perk_returns`: with a refund or without one (nobody paid a taka, or the money does not come back but the tokens do). A cause counts once
 * for each basket, all rows of a basket never give back more than its discounts, and the tokens stand in a new lot at COMMIT.
 * It takes the place of `refunds.token_released_taka` and `refunds.coupon_released_taka`: those stay 0, and the two guards that
 * looked at them go. A lot of the kind `refund_reissue` names a row of this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::RETURNS);
        DB::unprepared(self::LOTS);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::TAKE_AWAY);
        DB::unprepared(self::BUILT_BEFORE);
    }

    private const string RETURNS = <<<'SQL'
        CREATE TABLE perk_returns (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            checkout_id uuid NOT NULL,
            kind text NOT NULL,
            cause_ref uuid NOT NULL,
            refund_id uuid NULL,
            tier_taka bigint NOT NULL DEFAULT 0,
            coupon_taka bigint NOT NULL DEFAULT 0,
            token_taka bigint NOT NULL DEFAULT 0,
            tokens bigint NOT NULL DEFAULT 0,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT perk_returns_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
            CONSTRAINT perk_returns_refund_id_foreign FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT,
            CONSTRAINT perk_returns_kind_check CHECK (kind IN ('rule','hand','pass')),
            CONSTRAINT perk_returns_amounts_check CHECK (tier_taka >= 0 AND coupon_taka >= 0 AND token_taka >= 0 AND tokens >= token_taka
                AND tier_taka + coupon_taka + token_taka > 0 AND (token_taka = 0) = (tokens = 0)),
            CONSTRAINT perk_returns_cause_unique UNIQUE (checkout_id, kind, cause_ref)
        );
        CREATE INDEX perk_returns_refund_id_index ON perk_returns (refund_id) WHERE refund_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION perk_returns_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            s record;
        BEGIN
            IF TG_OP <> 'INSERT' THEN
                RAISE EXCEPTION 'perk return: a row is only added' USING ERRCODE = 'restrict_violation';
            END IF;
            IF NEW.refund_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM refunds WHERE id = NEW.refund_id AND checkout_id = NEW.checkout_id) THEN
                RAISE EXCEPTION 'perk return: refund % is not one of basket %', NEW.refund_id, NEW.checkout_id USING ERRCODE = 'check_violation';
            END IF;
            -- A no-op UPDATE, not only a lock: two returns of one basket wait for each other (repo CLAUDE.md).
            UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id
                RETURNING status, tokens_per_taka_snapshot, perk_discount_taka + loyalty_discount_taka AS tier, coupon_discount_taka, token_discount_taka INTO c;
            IF NOT FOUND THEN
                RETURN NEW; -- the foreign key reports it
            END IF;
            IF c.status NOT IN ('paid','free','partially_refunded','refunded') OR NEW.tokens <> NEW.token_taka * coalesce(c.tokens_per_taka_snapshot, 0) THEN
                RAISE EXCEPTION 'perk return: basket % is %, one taka was % tokens there', NEW.checkout_id, c.status, c.tokens_per_taka_snapshot
                    USING ERRCODE = 'check_violation';
            END IF;
            SELECT coalesce(sum(tier_taka), 0) + NEW.tier_taka AS tier, coalesce(sum(coupon_taka), 0) + NEW.coupon_taka AS coupon,
                   coalesce(sum(token_taka), 0) + NEW.token_taka AS token
              INTO s FROM perk_returns WHERE checkout_id = NEW.checkout_id;
            IF s.tier > c.tier OR s.coupon > c.coupon_discount_taka OR s.token > c.token_discount_taka THEN
                RAISE EXCEPTION 'perk return: basket % would give back more than its discounts (tier % of %, coupon % of %, tokens % of %)', NEW.checkout_id,
                    s.tier, c.tier, s.coupon, c.coupon_discount_taka, s.token, c.token_discount_taka USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER perk_returns_guard BEFORE INSERT OR UPDATE ON perk_returns
            FOR EACH ROW EXECUTE FUNCTION perk_returns_guard();
        CREATE TRIGGER perk_returns_no_delete BEFORE DELETE ON perk_returns
            FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete_but_sample();
        CREATE TRIGGER perk_returns_no_truncate BEFORE TRUNCATE ON perk_returns
            FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();

        CREATE OR REPLACE FUNCTION perk_returns_lot_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.tokens <> (SELECT coalesce(sum(l.amount), 0) FROM journal_entries e JOIN token_lots l ON l.earned_entry_id = e.id
                WHERE e.book = 'reward_tokens' AND e.kind = 'refund' AND e.source_type = 'perk_return' AND e.source_id = NEW.id) THEN
                RAISE EXCEPTION 'perk return %: % tokens come back, but there is no lot for them', NEW.id, NEW.tokens USING ERRCODE = 'check_violation';
            END IF;
            RETURN NULL;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER perk_returns_lot_check AFTER INSERT ON perk_returns DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION perk_returns_lot_check();
        SQL;

    private const string LOTS = <<<'SQL'
        DROP TRIGGER refunds_token_release_guard ON refunds;
        DROP TRIGGER refunds_reissue_final_guard ON refunds;
        DROP FUNCTION refunds_token_release_guard(), refunds_reissue_final_guard();
        ALTER TABLE refunds ADD CONSTRAINT refunds_no_perk_numbers_check CHECK (coupon_released_taka = 0 AND token_released_taka = 0);

        CREATE OR REPLACE FUNCTION perks_assert_lot_cause(p_lot uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            l record;
            e record;
            r record;
            v_kind text;
            v_credit bigint;
            v_users bigint;
        BEGIN
            SELECT * INTO l FROM token_lots WHERE id = p_lot;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT * INTO e FROM journal_entries WHERE id = l.earned_entry_id;
            v_kind := CASE l.source WHEN 'invite' THEN 'invite_reward' WHEN 'refund_reissue' THEN 'refund' ELSE 'token_earn' END;
            IF e.book <> 'reward_tokens' OR e.kind <> v_kind THEN
                RAISE EXCEPTION 'lot %: a % lot is earned by a token-book % entry, not a % % entry', p_lot, l.source, v_kind, e.book, e.kind
                    USING ERRCODE = 'check_violation';
            END IF;

            SELECT coalesce(sum(jl.credit_amount) FILTER (WHERE a.owner_id = l.user_id), 0),
                   count(DISTINCT a.owner_id) FILTER (WHERE jl.credit_amount > 0)
              INTO v_credit, v_users
              FROM journal_lines jl JOIN ledger_accounts a ON a.id = jl.account_id
             WHERE jl.entry_id = e.id AND a.code = 'T2000-user-tokens';
            IF v_credit <> l.amount THEN
                RAISE EXCEPTION 'lot % holds % tokens but its entry credits % to the user''s T2000', p_lot, l.amount, v_credit
                    USING ERRCODE = 'check_violation';
            END IF;
            IF (l.source = 'invite' AND v_users > 2) OR (l.source <> 'invite' AND v_users > 1) THEN
                RAISE EXCEPTION 'lot %: its % entry credits % users (an invite reward at most 2, any other entry 1)', p_lot, e.kind, v_users
                    USING ERRCODE = 'check_violation';
            END IF;

            IF l.source = 'service_purchase' THEN
                IF e.source_type <> 'checkout' OR e.source_id <> l.source_checkout_id THEN
                    RAISE EXCEPTION 'lot %: its entry is not the token_earn entry of checkout %', p_lot, l.source_checkout_id
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT status, payer_user_id INTO r FROM checkouts WHERE id = l.source_checkout_id;
                IF r.status IS DISTINCT FROM 'paid' OR r.payer_user_id IS DISTINCT FROM l.user_id THEN
                    RAISE EXCEPTION 'lot %: tokens are earned on a paid checkout of the payer; checkout % is %', p_lot, l.source_checkout_id, r.status
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSIF l.source = 'shop_purchase' THEN
                IF e.source_type <> 'shop_order' OR e.source_id <> md5(l.shop_order_ref)::uuid THEN
                    RAISE EXCEPTION 'lot %: its entry is not the token_earn entry of shop order %', p_lot, l.shop_order_ref
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSIF l.source = 'invite' THEN
                SELECT ir.reward_entry_id, ir.invitee_user_id, ic.user_id AS inviter_user_id INTO r
                  FROM invite_redemptions ir JOIN invite_codes ic ON ic.id = ir.invite_code_id
                 WHERE e.source_type = 'invite_redemption' AND ir.id = e.source_id;
                IF NOT FOUND OR r.reward_entry_id IS DISTINCT FROM e.id THEN
                    RAISE EXCEPTION 'lot %: its entry is not the reward of an invite redemption that names it', p_lot
                        USING ERRCODE = 'check_violation';
                END IF;
                IF l.user_id <> r.invitee_user_id AND l.user_id <> r.inviter_user_id THEN
                    RAISE EXCEPTION 'lot %: an invite reward goes to the inviter or the invitee, not user %', p_lot, l.user_id
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSE
                PERFORM 1 FROM perk_returns pr JOIN checkouts k ON k.id = pr.checkout_id
                 WHERE e.source_type = 'perk_return' AND pr.id = e.source_id AND k.payer_user_id = l.user_id AND l.amount = pr.tokens;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'lot %: its entry is not a return of % tokens to the payer', p_lot, l.amount
                        USING ERRCODE = 'check_violation';
                END IF;
            END IF;
        END;
        $$;
        DROP FUNCTION perks_assert_checkout_reissue(uuid);
        SQL;

    private const string TAKE_AWAY = <<<'SQL'
        DO $$
        DECLARE
            n bigint;
        BEGIN
            SELECT count(*) INTO n FROM perk_returns;
            IF n > 0 THEN
                RAISE EXCEPTION 'cannot go back: % perk returns', n USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        ALTER TABLE refunds DROP CONSTRAINT refunds_no_perk_numbers_check;
        DROP TABLE perk_returns;
        DROP FUNCTION perk_returns_guard(), perk_returns_lot_check();
        SQL;

    private const string BUILT_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION perks_assert_checkout_reissue(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_spent bigint;
            v_reissued bigint;
        BEGIN
            UPDATE checkouts SET updated_at = updated_at WHERE id = p_checkout RETURNING tokens_spent INTO v_spent;
            SELECT coalesce(sum(l.amount), 0) INTO v_reissued
              FROM token_lots l
              JOIN journal_entries e ON e.id = l.earned_entry_id
              JOIN refunds f ON f.id = e.source_id
             WHERE l.source = 'refund_reissue' AND e.source_type = 'refund' AND f.checkout_id = p_checkout;
            IF v_reissued > coalesce(v_spent, 0) THEN
                RAISE EXCEPTION 'checkout %: its refunds would re-issue % tokens, more than the % tokens it spent', p_checkout, v_reissued, coalesce(v_spent, 0)
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        CREATE OR REPLACE FUNCTION perks_assert_lot_cause(p_lot uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            l record;
            e record;
            r record;
            v_kind text;
            v_credit bigint;
            v_users bigint;
        BEGIN
            SELECT * INTO l FROM token_lots WHERE id = p_lot;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT * INTO e FROM journal_entries WHERE id = l.earned_entry_id;
            v_kind := CASE l.source WHEN 'invite' THEN 'invite_reward' WHEN 'refund_reissue' THEN 'refund' ELSE 'token_earn' END;
            IF e.book <> 'reward_tokens' OR e.kind <> v_kind THEN
                RAISE EXCEPTION 'lot %: a % lot is earned by a token-book % entry, not a % % entry', p_lot, l.source, v_kind, e.book, e.kind
                    USING ERRCODE = 'check_violation';
            END IF;

            SELECT coalesce(sum(jl.credit_amount) FILTER (WHERE a.owner_id = l.user_id), 0),
                   count(DISTINCT a.owner_id) FILTER (WHERE jl.credit_amount > 0)
              INTO v_credit, v_users
              FROM journal_lines jl JOIN ledger_accounts a ON a.id = jl.account_id
             WHERE jl.entry_id = e.id AND a.code = 'T2000-user-tokens';
            IF v_credit <> l.amount THEN
                RAISE EXCEPTION 'lot % holds % tokens but its entry credits % to the user''s T2000', p_lot, l.amount, v_credit
                    USING ERRCODE = 'check_violation';
            END IF;
            IF (l.source = 'invite' AND v_users > 2) OR (l.source <> 'invite' AND v_users > 1) THEN
                RAISE EXCEPTION 'lot %: its % entry credits % users (an invite reward at most 2, any other entry 1)', p_lot, e.kind, v_users
                    USING ERRCODE = 'check_violation';
            END IF;

            IF l.source = 'service_purchase' THEN
                IF e.source_type <> 'checkout' OR e.source_id <> l.source_checkout_id THEN
                    RAISE EXCEPTION 'lot %: its entry is not the token_earn entry of checkout %', p_lot, l.source_checkout_id
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT status, payer_user_id INTO r FROM checkouts WHERE id = l.source_checkout_id;
                IF r.status IS DISTINCT FROM 'paid' OR r.payer_user_id IS DISTINCT FROM l.user_id THEN
                    RAISE EXCEPTION 'lot %: tokens are earned on a paid checkout of the payer; checkout % is %', p_lot, l.source_checkout_id, r.status
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSIF l.source = 'shop_purchase' THEN
                IF e.source_type <> 'shop_order' OR e.source_id <> md5(l.shop_order_ref)::uuid THEN
                    RAISE EXCEPTION 'lot %: its entry is not the token_earn entry of shop order %', p_lot, l.shop_order_ref
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSIF l.source = 'invite' THEN
                SELECT ir.reward_entry_id, ir.invitee_user_id, ic.user_id AS inviter_user_id INTO r
                  FROM invite_redemptions ir JOIN invite_codes ic ON ic.id = ir.invite_code_id
                 WHERE e.source_type = 'invite_redemption' AND ir.id = e.source_id;
                IF NOT FOUND OR r.reward_entry_id IS DISTINCT FROM e.id THEN
                    RAISE EXCEPTION 'lot %: its entry is not the reward of an invite redemption that names it', p_lot
                        USING ERRCODE = 'check_violation';
                END IF;
                IF l.user_id <> r.invitee_user_id AND l.user_id <> r.inviter_user_id THEN
                    RAISE EXCEPTION 'lot %: an invite reward goes to the inviter or the invitee, not user %', p_lot, l.user_id
                        USING ERRCODE = 'check_violation';
                END IF;
            ELSE
                SELECT f.status, f.token_released_taka, f.checkout_id, k.payer_user_id, k.tokens_per_taka_snapshot INTO r
                  FROM refunds f JOIN checkouts k ON k.id = f.checkout_id
                 WHERE e.source_type = 'refund' AND f.id = e.source_id;
                IF NOT FOUND OR r.payer_user_id IS DISTINCT FROM l.user_id THEN
                    RAISE EXCEPTION 'lot %: its entry is not the token re-issue of a refund of a checkout paid by user %', p_lot, l.user_id
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Security review 13 Dec: only a refund that has succeeded gives tokens back (a requested, approved
                -- or initiated one may still be rejected or fail; refunds_reissue_final_guard keeps it succeeded).
                IF r.status <> 'succeeded' THEN
                    RAISE EXCEPTION 'lot %: refund % is %, it re-issues no tokens (only a succeeded refund does)', p_lot, e.source_id, r.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF l.amount > r.token_released_taka * coalesce(r.tokens_per_taka_snapshot, 0) THEN
                    RAISE EXCEPTION 'lot %: re-issues % tokens, more than the refund released (% taka x % tokens per taka)', p_lot, l.amount,
                        r.token_released_taka, coalesce(r.tokens_per_taka_snapshot, 0)
                        USING ERRCODE = 'check_violation';
                END IF;
                PERFORM perks_assert_checkout_reissue(r.checkout_id);
            END IF;
        END;
        $$;

        CREATE OR REPLACE FUNCTION refunds_token_release_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_discount bigint;
            v_released bigint;
        BEGIN
            UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING token_discount_taka INTO v_discount;
            IF NOT FOUND THEN
                RETURN NULL; -- the checkout FK reports it
            END IF;
            SELECT coalesce(sum(token_released_taka), 0) INTO v_released FROM refunds
             WHERE checkout_id = NEW.checkout_id AND status IN ('requested','approved','initiated','succeeded');
            IF v_released > v_discount THEN
                RAISE EXCEPTION 'refunds of checkout % would release % taka of token discount, more than the % taka it had', NEW.checkout_id, v_released, v_discount
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NULL;
        END;
        $$;
        CREATE TRIGGER refunds_token_release_guard AFTER INSERT OR UPDATE OF status, token_released_taka, checkout_id ON refunds
            FOR EACH ROW EXECUTE FUNCTION refunds_token_release_guard();

        CREATE OR REPLACE FUNCTION refunds_reissue_final_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.status IN ('rejected','failed') AND EXISTS (
                SELECT 1 FROM journal_entries e JOIN token_lots l ON l.earned_entry_id = e.id
                 WHERE e.book = 'reward_tokens' AND e.kind = 'refund' AND e.source_type = 'refund' AND e.source_id = OLD.id) THEN
                RAISE EXCEPTION 'refund % has re-issued tokens: it cannot become %', OLD.id, NEW.status
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER refunds_reissue_final_guard BEFORE UPDATE OF status ON refunds
            FOR EACH ROW WHEN (NEW.status IS DISTINCT FROM OLD.status) EXECUTE FUNCTION refunds_reissue_final_guard();
        SQL;
};
