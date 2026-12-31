<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * What a consult will earn (plan-WP-14 decision 6, 014015): one row for each paid basket of a consult that is over. It is born waiting, with
 * the end of the consult, and counts days later, when the money is final; the counting comes with part 14b.
 *
 * The database writes both days itself, so nobody makes money final earlier, and it works out the ceiling. A row is counted or dropped once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE perk_credits (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                checkout_id uuid NOT NULL,
                user_id uuid NOT NULL,
                earn_rule_id uuid NULL,
                consult_ended_at timestamptz(6) NOT NULL,
                ready_at timestamptz(6) NOT NULL,
                state text NOT NULL DEFAULT 'waiting',
                base_taka bigint NULL,
                tokens bigint NULL,
                counted_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT perk_credits_checkout_id_unique UNIQUE (checkout_id),
                CONSTRAINT perk_credits_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                -- Who earns is who paid.
                CONSTRAINT perk_credits_checkout_payer_foreign FOREIGN KEY (checkout_id, user_id) REFERENCES checkouts (id, payer_user_id) ON DELETE RESTRICT,
                CONSTRAINT perk_credits_earn_rule_id_foreign FOREIGN KEY (earn_rule_id) REFERENCES token_earn_rules (id) ON DELETE RESTRICT,
                CONSTRAINT perk_credits_state_check CHECK (state IN ('waiting','counted','dropped')),
                CONSTRAINT perk_credits_counted_check CHECK ((state = 'counted') = (counted_at IS NOT NULL AND base_taka IS NOT NULL AND tokens IS NOT NULL)),
                CONSTRAINT perk_credits_tokens_check CHECK (base_taka >= 0 AND tokens BETWEEN 0 AND 100000 AND (base_taka > 0 OR tokens = 0))
            );
            -- Q: whose money may be final now.
            CREATE INDEX perk_credits_due_index ON perk_credits (ready_at) WHERE state = 'waiting';
            -- Q: what a login spent on consults that ended in the window.
            CREATE INDEX perk_credits_user_window_index ON perk_credits (user_id, consult_ended_at) INCLUDE (base_taka) WHERE state = 'counted';
            CREATE INDEX perk_credits_user_id_index ON perk_credits (user_id);
            CREATE INDEX perk_credits_earn_rule_id_index ON perk_credits (earn_rule_id) WHERE earn_rule_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION perk_credits_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                c record;
                e record;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.state <> 'waiting' THEN
                        RAISE EXCEPTION 'a perk credit is born waiting' USING ERRCODE = 'check_violation';
                    END IF;
                    SELECT purpose_type, purpose_id, status INTO c FROM checkouts WHERE id = NEW.checkout_id;
                    IF NOT FOUND THEN
                        RETURN NEW; -- the foreign key reports it
                    END IF;
                    SELECT ended_at, service_outcome INTO e FROM consults WHERE booking_id = c.purpose_id;
                    IF c.purpose_type <> 'booking' OR c.status NOT IN ('paid','partially_refunded') OR e.ended_at IS NULL OR e.service_outcome IS NULL THEN
                        RAISE EXCEPTION 'perk credit: the consult of basket % (%) is not over, or nobody has decided about it', NEW.checkout_id, c.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    NEW.consult_ended_at := e.ended_at;
                    NEW.ready_at := e.ended_at + perks_setting('payouts.earnings_hold_days') * interval '1 day';
                    RETURN NEW;
                END IF;
                IF OLD.state <> 'waiting' OR NEW.ready_at < OLD.ready_at
                   OR (NEW.id, NEW.checkout_id, NEW.user_id, NEW.consult_ended_at) IS DISTINCT FROM (OLD.id, OLD.checkout_id, OLD.user_id, OLD.consult_ended_at) THEN
                    RAISE EXCEPTION 'perk credit of basket %: it is %; only its counting is written, once, and never sooner', OLD.checkout_id, OLD.state
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.state = 'counted' THEN
                    -- A no-op UPDATE: a refund of this basket at the same moment waits, or is waited for.
                    UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id
                        RETURNING status, greatest(0, money_paid_taka - dues_added_taka - refunded_taka) AS kept INTO c;
                    IF c.status NOT IN ('paid','partially_refunded') OR NEW.base_taka > c.kept OR OLD.ready_at > now() THEN
                        RAISE EXCEPTION 'perk credit of basket %: % taka do not count (basket %, % kept, ready %)', NEW.checkout_id, NEW.base_taka, c.status,
                            c.kept, OLD.ready_at USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.tokens > NEW.base_taka * perks_setting('tokens.max_earn_bp') * perks_setting('tokens.per_taka') / 10000 THEN
                        RAISE EXCEPTION 'perk credit of basket %: % tokens are more than % taka may earn', NEW.checkout_id, NEW.tokens, NEW.base_taka
                            USING ERRCODE = 'check_violation';
                    END IF;
                    NEW.counted_at := now();
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER perk_credits_guard BEFORE INSERT OR UPDATE ON perk_credits
                FOR EACH ROW EXECUTE FUNCTION perk_credits_guard();
            CREATE TRIGGER perk_credits_no_delete BEFORE DELETE ON perk_credits
                FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete_but_sample();
            CREATE TRIGGER perk_credits_no_truncate BEFORE TRUNCATE ON perk_credits
                FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();

            CREATE OR REPLACE FUNCTION perk_credits_lot_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.state = 'counted' AND NEW.tokens <> (SELECT coalesce(sum(amount), 0) FROM token_lots WHERE source_checkout_id = NEW.checkout_id) THEN
                    RAISE EXCEPTION 'perk credit of basket %: % tokens are earned, the lot says something else', NEW.checkout_id, NEW.tokens
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER perk_credits_lot_check AFTER UPDATE ON perk_credits DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION perk_credits_lot_check();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE
                n bigint;
            BEGIN
                SELECT count(*) INTO n FROM perk_credits;
                IF n > 0 THEN
                    RAISE EXCEPTION 'cannot go back: % perk credits', n USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;
            DROP TABLE perk_credits;
            DROP FUNCTION perk_credits_guard(), perk_credits_lot_check();
            SQL);
    }
};
