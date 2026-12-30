<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Two people for what we give away (plan-WP-14, 014010).
 *
 * - `coupon_cost`: a coupon that is on has a number of uses, a percent coupon also a largest sum. What the coupons that one person switched
 *   on within 30 days can cost together, above `money.two_person_threshold_taka`, needs a second person first. Coupons that somebody
 *   agreed to, at what they cost now, do not count again.
 * - `step_terms`: a loyalty step or a shop tier goes on, or gives more while it is on, only in the transaction in which a second person agreed
 *   to exactly these terms.
 * - Four settings that make tokens out of nothing go on the list of settings that need a second person.
 *
 * Nothing that is on today is switched off: the guards ask at the next change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::COUPONS);
        DB::unprepared(self::STEPS);
        DB::unprepared(self::SETTINGS);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::TAKE_AWAY);
        DB::unprepared(self::BUILT_BEFORE);
    }

    private const string COUPONS = <<<'SQL'
        ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check;
        ALTER TABLE money_approvals
            ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout','held_payment',
                'bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value','coupon_cost','step_terms')),
            ADD CONSTRAINT money_approvals_step_payload_check CHECK (kind <> 'step_terms' OR payload IS NOT NULL);

        -- Who is asked about a coupon is asked about the terms that stand there: a change at the same moment waits, or is waited for.
        CREATE OR REPLACE FUNCTION money_approvals_coupon_row() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            UPDATE coupons SET updated_at = updated_at WHERE id = NEW.subject_id;
            IF NOT FOUND THEN
                RAISE EXCEPTION 'approval: coupon % is not there', NEW.subject_id USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER money_approvals_coupon_row BEFORE INSERT ON money_approvals
            FOR EACH ROW WHEN (NEW.kind = 'coupon_cost') EXECUTE FUNCTION money_approvals_coupon_row();

        ALTER TABLE coupons
            ADD COLUMN switched_on_by uuid NULL,
            ADD COLUMN switched_on_at timestamptz(6) NULL,
            ADD CONSTRAINT coupons_switched_on_by_foreign FOREIGN KEY (switched_on_by) REFERENCES users (id) ON DELETE RESTRICT;
        CREATE INDEX coupons_switched_on_index ON coupons (switched_on_by, switched_on_at) WHERE switched_on_by IS NOT NULL;
        -- Q: the list of the office, newest first.
        CREATE INDEX coupons_newest_index ON coupons (created_at DESC, id DESC);

        -- NULL: nobody can say what it costs at most.
        CREATE OR REPLACE FUNCTION perks_coupon_cost(p_kind text, p_taka bigint, p_most bigint, p_uses integer) RETURNS numeric
        LANGUAGE sql IMMUTABLE AS $$
            SELECT p_uses::numeric * CASE WHEN p_kind = 'fixed' THEN least(p_taka, coalesce(p_most, p_taka)) ELSE p_most END
        $$;

        -- What the coupons that this person switched on alone in 30 days can cost, one of them left out. A yes counts for the cost of today only:
        -- a coupon that was raised after a yes to a smaller sum stands in it with all of its cost.
        CREATE OR REPLACE FUNCTION perks_coupons_alone(p_user uuid, p_but uuid) RETURNS numeric
        LANGUAGE sql STABLE AS $$
            SELECT coalesce(sum(perks_coupon_cost(c.kind, c.value_taka, c.max_discount_taka, c.max_uses)), 0) FROM coupons c
             WHERE c.switched_on_by = p_user AND c.switched_on_at > now() - interval '30 days' AND c.id <> p_but
               AND NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'coupon_cost' AND a.subject_id = c.id AND a.status = 'approved'
                   AND a.amount_taka >= perks_coupon_cost(c.kind, c.value_taka, c.max_discount_taka, c.max_uses))
        $$;

        CREATE OR REPLACE FUNCTION coupons_cost_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_cost numeric;
            v_others numeric;
            v_new boolean;
        BEGIN
            v_cost := perks_coupon_cost(NEW.kind, NEW.value_taka, NEW.max_discount_taka, NEW.max_uses);
            v_new := NEW.is_active;
            IF TG_OP = 'UPDATE' THEN
                v_new := v_new AND (NOT OLD.is_active OR v_cost IS NULL
                    OR v_cost > coalesce(perks_coupon_cost(OLD.kind, OLD.value_taka, OLD.max_discount_taka, OLD.max_uses), 0));
                IF NOT v_new THEN
                    -- Nobody writes another day or another name over it.
                    NEW.switched_on_by := OLD.switched_on_by;
                    NEW.switched_on_at := OLD.switched_on_at;
                END IF;
            END IF;
            IF NOT v_new THEN
                RETURN NEW;
            END IF;
            IF v_cost IS NULL THEN
                RAISE EXCEPTION 'coupon %: it needs a number of uses, and a percent coupon a largest sum', NEW.code USING ERRCODE = 'check_violation';
            END IF;
            NEW.switched_on_by := coalesce(NEW.switched_on_by, NEW.created_by);
            NEW.switched_on_at := now();
            -- Two coupons of one person at the same moment wait for each other here.
            UPDATE users SET updated_at = updated_at WHERE id = NEW.switched_on_by;
            v_others := perks_coupons_alone(NEW.switched_on_by, NEW.id);
            IF v_cost + v_others > perks_setting('money.two_person_threshold_taka')
               AND NOT EXISTS (SELECT 1 FROM money_approvals WHERE kind = 'coupon_cost' AND subject_id = NEW.id AND status = 'approved'
                   AND amount_taka >= v_cost) THEN
                RAISE EXCEPTION 'coupon %: it can cost % taka, with the others of this person in 30 days %, a second person must agree first',
                    NEW.code, v_cost, v_cost + v_others USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER coupons_cost_guard BEFORE INSERT OR UPDATE ON coupons
            FOR EACH ROW EXECUTE FUNCTION coupons_cost_guard();
        SQL;

    private const string STEPS = <<<'SQL'
        CREATE OR REPLACE FUNCTION perks_step_terms(p_table text, p_row jsonb) RETURNS jsonb
        LANGUAGE sql IMMUTABLE AS $$
            SELECT jsonb_build_object('table', p_table, 'discount_bp', p_row->'discount_bp', 'max_discount_taka', p_row->'max_discount_taka',
                'applies_to', p_row->'applies_to', 'measure', p_row->'measure', 'threshold', p_row->'threshold')
        $$;

        CREATE OR REPLACE FUNCTION perks_step_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            n jsonb := to_jsonb(NEW);
            o jsonb;
            v_ask boolean;
        BEGIN
            v_ask := NEW.is_active AND coalesce((n->>'valid_to')::timestamptz > now(), true);
            IF v_ask AND TG_OP = 'UPDATE' THEN
                o := to_jsonb(OLD);
                v_ask := NOT (OLD.is_active AND coalesce((o->>'valid_to')::timestamptz > now(), true))
                    OR NEW.discount_bp > OLD.discount_bp
                    OR coalesce(NEW.max_discount_taka, 9223372036854775807) > coalesce(OLD.max_discount_taka, 9223372036854775807)
                    OR NOT NEW.applies_to <@ OLD.applies_to
                    -- Another way to count gives the step to other people; a lower number of the same way gives it to more.
                    OR (n->'measure') IS DISTINCT FROM (o->'measure')
                    OR coalesce((n->>'threshold')::bigint < (o->>'threshold')::bigint, false);
            END IF;
            IF v_ask AND NOT EXISTS (SELECT 1 FROM money_approvals WHERE kind = 'step_terms' AND subject_id = NEW.id AND status = 'approved'
                AND decided_at = now() AND payload = perks_step_terms(TG_TABLE_NAME, n)) THEN
                RAISE EXCEPTION '% %: a second person must agree to these terms', TG_TABLE_NAME, NEW.key USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER perk_tiers_step_guard BEFORE INSERT OR UPDATE ON perk_tiers
            FOR EACH ROW EXECUTE FUNCTION perks_step_guard();
        CREATE TRIGGER loyalty_tiers_step_guard BEFORE INSERT OR UPDATE ON loyalty_tiers
            FOR EACH ROW EXECUTE FUNCTION perks_step_guard();
        SQL;

    private const string SETTINGS = <<<'SQL'
        CREATE OR REPLACE FUNCTION setting_changes_second_person() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.key <> ALL (ARRAY['money.two_person_threshold_taka','tokens.per_taka','tokens.max_earn_bp',
                'invite.reward_tokens','invite.reward_tokens_new_user']) THEN
                RETURN NEW;
            END IF;
            IF NEW.effective_from > NEW.changed_at THEN
                RAISE EXCEPTION 'setting % needs a second person and counts at once, never from a later day', NEW.key
                    USING ERRCODE = 'check_violation';
            END IF;
            -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
            IF NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'setting_value' AND a.status = 'approved'
                AND a.payload ->> 'key' = NEW.key AND a.payload -> 'value' = coalesce(NEW.new_value, 'null'::jsonb)
                AND a.decided_by = NEW.changed_by AND a.decided_at = now()) THEN
                RAISE EXCEPTION 'setting % needs the agreement of a second person in the same transaction', NEW.key
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;

    private const string TAKE_AWAY = <<<'SQL'
        DO $$
        DECLARE
            n bigint;
        BEGIN
            SELECT count(*) INTO n FROM money_approvals WHERE kind IN ('coupon_cost','step_terms');
            IF n > 0 THEN
                RAISE EXCEPTION 'cannot go back: % approvals of a coupon or a step', n USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        DROP TRIGGER loyalty_tiers_step_guard ON loyalty_tiers;
        DROP TRIGGER perk_tiers_step_guard ON perk_tiers;
        DROP FUNCTION perks_step_guard(), perks_step_terms(text, jsonb);
        DROP TRIGGER coupons_cost_guard ON coupons;
        DROP FUNCTION coupons_cost_guard(), perks_coupons_alone(uuid, uuid), perks_coupon_cost(text, bigint, bigint, integer);
        DROP INDEX coupons_newest_index;
        ALTER TABLE coupons DROP COLUMN switched_on_by, DROP COLUMN switched_on_at;
        DROP TRIGGER money_approvals_coupon_row ON money_approvals;
        DROP FUNCTION money_approvals_coupon_row();
        ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_step_payload_check, DROP CONSTRAINT money_approvals_kind_check,
            ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout','held_payment',
                'bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value'));
        SQL;

    private const string BUILT_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION setting_changes_second_person() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.key <> ALL (ARRAY['money.two_person_threshold_taka']) THEN
                RETURN NEW;
            END IF;
            IF NEW.effective_from > NEW.changed_at THEN
                RAISE EXCEPTION 'setting % needs a second person and counts at once, never from a later day', NEW.key
                    USING ERRCODE = 'check_violation';
            END IF;
            -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
            IF NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'setting_value' AND a.status = 'approved'
                AND a.payload ->> 'key' = NEW.key AND a.payload -> 'value' = coalesce(NEW.new_value, 'null'::jsonb)
                AND a.decided_by = NEW.changed_by AND a.decided_at = now()) THEN
                RAISE EXCEPTION 'setting % needs the agreement of a second person in the same transaction', NEW.key
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        SQL;
};
