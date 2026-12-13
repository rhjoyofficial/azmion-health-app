<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M14 part 2 (spec/02 sections 9.1 and 15; FR-BNC-06, FR-PAY-12, CR-09; plan-WP-05 decisions 6 and 8, review items
 * R1, R2, R13): token_earn_rules, token_lots with the token book invariants, loyalty_tiers, loyalty_status.
 * The journal (WP-02 kit) is the append-only record of every token; token_lots is the per-lot projection used for
 * FIFO spend and expiry. The database ties both together; a gap here spends tokens twice or invents them.
 *
 * How each token movement is posted (the contract the WP-14 Actions follow; anything else is refused at COMMIT):
 *   earn on a service purchase  token_earn    source ('checkout', checkout id)          T1000 Dr / T2000 (payer) Cr, one lot
 *   earn on a shop purchase     token_earn    source ('shop_order', md5(shop_order_ref)::uuid)  T1000 Dr / T2000 Cr, one lot
 *   invite reward               invite_reward source ('invite_redemption', redemption id) T2000 Cr for the inviter and/or the
 *                                                                                      invitee, one lot each
 *   refund re-issue (6t, 7t)    refund        source ('refund', refund id)              T1000 Dr / T2000 (payer) Cr, one lot
 *   redeem (1t)                 checkout_settled source ('checkout', checkout id)      T2000 (payer) Dr = tokens_spent / T3000 Cr
 *   expiry (14t)                token_expire  source ('token_lot', lot id)              T2000 (lot owner) Dr = what the lot had / T3100 Cr
 * Finance corrections that touch T2000 are refused (carried, plan "Carried to later plans").
 *
 * token_lots
 * - Spec CHECKs, plus: the source CHECK per source (decision 6); UNIQUE source_checkout_id and UNIQUE shop_order_ref
 *   (one lot per cause; the source CHECK leaves each NULL for the other sources, so the plain UNIQUE is the plan's
 *   partial one); earn_rule_id only on purchase lots; composite FK (source_checkout_id, user_id) -> checkouts
 *   (id, payer_user_id): the earner is the payer (decision 5).
 * - UNIQUE (earned_entry_id, user_id) and UNIQUE (earned_entry_id) WHERE source <> 'invite' (departure from the
 *   spec's plain UNIQUE earned_entry_id: R1 lets one invite_reward entry credit the inviter and the invitee, one lot
 *   each, because the kit allows one entry per source).
 * - New columns expired_tokens, expired_at (departure, spec change): R1 asks that an expiry debit equal what the lot
 *   held when it dropped to 0 in the same transaction; the old remaining is gone at COMMIT, so the expiring UPDATE
 *   stamps it: expired_tokens must equal the remaining before the UPDATE, remaining goes to 0 in that UPDATE, the
 *   lot must have expired (expires_at <= now()), and expired_at is set to the transaction time by the trigger.
 * - token_lots_guard: born full (remaining = amount) and unexpired; the earned entry was created in this same
 *   transaction (journal_entries.created_at is stamped with now() by the kit), so an old entry can never back a new
 *   lot (R1 attack a); after insert only remaining (down only) and the one-time expiry stamp change; an expired lot is
 *   final. DELETE and TRUNCATE refused (R2).
 * - token_lots_book_check (deferred, at COMMIT; R1): the lot's entry is in the token book and its kind fits the
 *   source; the entry's source is the lot's cause (a paid checkout of this payer; the shop order ref; the invite
 *   redemption that names this entry, for its inviter or invitee; the refund of a checkout of this payer, not
 *   rejected or failed, and the lot is at most token_released_taka x tokens_per_taka_snapshot); the entry's T2000
 *   credit for the lot's user equals the amount; an invite entry credits at most 2 users, any other exactly 1; and
 *   the totals check below. On the expiring UPDATE: exactly one token_expire entry of this lot, made in the same
 *   transaction, whose T2000 debit is the stamped amount.
 * - journal_lines_token_book_check (deferred, on every T2000 line; R1): the account is a user's; a credit has its
 *   lot; a debit belongs to the redeem entry of a settled checkout of that payer whose tokens_spent it equals, or to
 *   the expiry entry of a lot of that user, else it is refused; and the totals check.
 * - checkouts_token_redeem_check (deferred, when a checkout becomes paid or free; R1 attack c): exactly one redeem
 *   entry when tokens_spent > 0, debiting the payer's T2000 by tokens_spent, and none when 0.
 * - Totals (decision 6): per user touched, sum(token_lots.remaining) = the user's T2000 balance, computed from the
 *   journal lines (the truth; ledger_balances is a cache). It first makes a no-op UPDATE of the user's T2000
 *   ledger_accounts row (the row always exists when the user has any token line; ledger_balances may not, for a raw
 *   write), so two transactions touching one user's tokens serialise at READ COMMITTED and the second gets a
 *   serialization error at REPEATABLE READ (repo CLAUDE.md). Never below zero: remaining >= 0 on every lot.
 *
 * - Re-issue caps (security review 13 Dec, departure 51): a refund_reissue lot needs a succeeded refund; the lots of
 *   all refunds of one checkout never pass its tokens_spent (perks_assert_checkout_reissue, no-op UPDATE of the
 *   checkout row); the live refunds of a checkout never release more than its token_discount_taka
 *   (refunds_token_release_guard); a refund with a re-issue lot never becomes rejected or failed
 *   (refunds_reissue_final_guard).
 *
 * token_earn_rules: spec CHECKs (booking_kind from the full bookings.kind list, R15) plus max_amount_taka >= 0; terms
 *   are immutable after insert (R13; only name, priority, valid_to and is_active change: a new term is a new row).
 *   partner_service_id points at a WP-05 table of group C: plain indexed uuid (the lead adds the FK in 001900).
 * loyalty_tiers (decision 8, R13): applies_to a non-empty subset of booking, doctor_chat, package, plan,
 *   service_order; valid_to > valid_from; terms immutable after insert (only names, sort, valid_to and is_active
 *   change). The rules on checkouts (tier CHECK and applies_to trigger) are the lead's, in 001900.
 * loyalty_status: counters >= 0, user frozen, computed_at only moves forward; DELETE and TRUNCATE refused (R2).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE token_earn_rules (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                name text NOT NULL,
                transaction_type text NOT NULL,
                booking_kind text NULL,
                mode text NULL,
                doctor_id uuid NULL,
                speciality_id uuid NULL,
                partner_service_id uuid NULL,
                min_amount_taka bigint NULL,
                max_amount_taka bigint NULL,
                tokens_per_taka integer NULL,
                fixed_tokens integer NULL,
                priority smallint NOT NULL DEFAULT 100,
                valid_from timestamptz(6) NOT NULL,
                valid_to timestamptz(6) NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_by uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT token_earn_rules_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT token_earn_rules_speciality_id_foreign FOREIGN KEY (speciality_id) REFERENCES specialities (id) ON DELETE RESTRICT,
                CONSTRAINT token_earn_rules_created_by_foreign FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT token_earn_rules_transaction_type_check CHECK (transaction_type IN
                    ('consult','doctor_chat','package','plan','service_order','shop_purchase','any')),
                CONSTRAINT token_earn_rules_booking_kind_check CHECK (booking_kind IN
                    ('scheduled','instant','follow_up','referral','report_followup','alert_followup')),
                CONSTRAINT token_earn_rules_mode_check CHECK (mode IN ('video','audio')),
                CONSTRAINT token_earn_rules_min_amount_taka_check CHECK (min_amount_taka >= 0),
                CONSTRAINT token_earn_rules_max_amount_taka_check CHECK (max_amount_taka >= 0),
                CONSTRAINT token_earn_rules_amount_range_check CHECK (
                    max_amount_taka IS NULL OR min_amount_taka IS NULL OR max_amount_taka >= min_amount_taka),
                CONSTRAINT token_earn_rules_tokens_per_taka_check CHECK (tokens_per_taka >= 0),
                CONSTRAINT token_earn_rules_fixed_tokens_check CHECK (fixed_tokens >= 0),
                CONSTRAINT token_earn_rules_one_rate_check CHECK ((tokens_per_taka IS NULL) <> (fixed_tokens IS NULL)),
                CONSTRAINT token_earn_rules_valid_range_check CHECK (valid_to IS NULL OR valid_to > valid_from)
            );
            -- Q: rule match at earn.
            CREATE INDEX token_earn_rules_match_index ON token_earn_rules (transaction_type, is_active, priority DESC);
            CREATE INDEX token_earn_rules_doctor_id_index ON token_earn_rules (doctor_id) WHERE doctor_id IS NOT NULL;
            CREATE INDEX token_earn_rules_speciality_id_index ON token_earn_rules (speciality_id) WHERE speciality_id IS NOT NULL;
            CREATE INDEX token_earn_rules_partner_service_id_index ON token_earn_rules (partner_service_id) WHERE partner_service_id IS NOT NULL;
            CREATE INDEX token_earn_rules_created_by_index ON token_earn_rules (created_by);

            -- R13: a lot pins its rule, so the terms never change; a new term is a new rule.
            CREATE OR REPLACE FUNCTION token_earn_rules_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.id, NEW.transaction_type, NEW.booking_kind, NEW.mode, NEW.doctor_id, NEW.speciality_id,
                    NEW.partner_service_id, NEW.min_amount_taka, NEW.max_amount_taka, NEW.tokens_per_taka,
                    NEW.fixed_tokens, NEW.valid_from, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.transaction_type, OLD.booking_kind, OLD.mode, OLD.doctor_id, OLD.speciality_id,
                    OLD.partner_service_id, OLD.min_amount_taka, OLD.max_amount_taka, OLD.tokens_per_taka,
                    OLD.fixed_tokens, OLD.valid_from, OLD.created_by) THEN
                    RAISE EXCEPTION 'token earn rule %: its terms never change (only name, priority, valid_to and is_active); a new term is a new rule', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER token_earn_rules_guard BEFORE UPDATE ON token_earn_rules
                FOR EACH ROW EXECUTE FUNCTION token_earn_rules_guard();

            CREATE TABLE token_lots (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                earned_entry_id uuid NOT NULL,
                source text NOT NULL,
                source_checkout_id uuid NULL,
                shop_order_ref text NULL,
                earn_rule_id uuid NULL,
                amount bigint NOT NULL,
                remaining bigint NOT NULL,
                expires_at timestamptz(6) NOT NULL,
                expired_tokens bigint NULL,
                expired_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT token_lots_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT token_lots_earned_entry_id_foreign FOREIGN KEY (earned_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                -- Decision 5: the earner of a service purchase lot is the checkout's payer.
                CONSTRAINT token_lots_source_checkout_payer_foreign FOREIGN KEY (source_checkout_id, user_id)
                    REFERENCES checkouts (id, payer_user_id) ON DELETE RESTRICT,
                CONSTRAINT token_lots_earn_rule_id_foreign FOREIGN KEY (earn_rule_id) REFERENCES token_earn_rules (id) ON DELETE RESTRICT,
                CONSTRAINT token_lots_entry_user_unique UNIQUE (earned_entry_id, user_id),
                CONSTRAINT token_lots_source_checkout_id_unique UNIQUE (source_checkout_id),
                CONSTRAINT token_lots_shop_order_ref_unique UNIQUE (shop_order_ref),
                CONSTRAINT token_lots_source_check CHECK (source IN ('service_purchase','shop_purchase','invite','refund_reissue')),
                CONSTRAINT token_lots_source_ref_check CHECK (
                    (source = 'service_purchase' AND source_checkout_id IS NOT NULL AND shop_order_ref IS NULL)
                    OR (source = 'shop_purchase' AND shop_order_ref IS NOT NULL AND source_checkout_id IS NULL)
                    OR (source IN ('invite','refund_reissue') AND source_checkout_id IS NULL AND shop_order_ref IS NULL)),
                CONSTRAINT token_lots_earn_rule_check CHECK (earn_rule_id IS NULL OR source IN ('service_purchase','shop_purchase')),
                CONSTRAINT token_lots_amount_check CHECK (amount > 0),
                CONSTRAINT token_lots_remaining_check CHECK (remaining BETWEEN 0 AND amount),
                CONSTRAINT token_lots_expired_pair_check CHECK ((expired_tokens IS NULL) = (expired_at IS NULL)),
                CONSTRAINT token_lots_expired_tokens_check CHECK (expired_tokens IS NULL OR (expired_tokens > 0 AND remaining = 0))
            );
            -- One lot per entry, except the invite reward (one lot for the inviter, one for the invitee).
            CREATE UNIQUE INDEX token_lots_earned_entry_id_unique ON token_lots (earned_entry_id) WHERE source <> 'invite';
            -- Q: FIFO spend, expiry job (open lots only). The full user index serves the users RESTRICT check and the totals.
            CREATE INDEX token_lots_fifo_index ON token_lots (user_id, expires_at) WHERE remaining > 0;
            CREATE INDEX token_lots_user_id_index ON token_lots (user_id);
            CREATE INDEX token_lots_earn_rule_id_index ON token_lots (earn_rule_id) WHERE earn_rule_id IS NOT NULL;

            -- Decision 6 totals: the lots of a user hold exactly the user's T2000 balance (from the journal lines).
            CREATE OR REPLACE FUNCTION perks_assert_token_totals(p_user uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                v_account uuid;
                v_book bigint := 0;
                v_lots bigint;
            BEGIN
                -- A no-op UPDATE, not only a lock (repo CLAUDE.md): a second transaction on this user's tokens waits here,
                -- and at REPEATABLE READ it gets a serialization error instead of checking an old snapshot.
                UPDATE ledger_accounts SET updated_at = updated_at
                 WHERE book = 'reward_tokens' AND code = 'T2000-user-tokens' AND owner_type = 'user' AND owner_id = p_user
                 RETURNING id INTO v_account;
                IF v_account IS NOT NULL THEN
                    SELECT coalesce(sum(credit_amount), 0) - coalesce(sum(debit_amount), 0) INTO v_book
                      FROM journal_lines WHERE account_id = v_account;
                END IF;
                SELECT coalesce(sum(remaining), 0) INTO v_lots FROM token_lots WHERE user_id = p_user;
                IF v_lots <> v_book THEN
                    RAISE EXCEPTION 'token book of user %: the lots hold % tokens but the T2000 account holds %', p_user, v_lots, v_book
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            -- R1: a redeem is the one checkout_settled token entry of a settled checkout, on its payer, for tokens_spent.
            CREATE OR REPLACE FUNCTION perks_assert_checkout_redeem(p_checkout uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                c record;
                v_entries bigint;
                v_entry uuid;
                v_payer_debit bigint;
                v_other_debits bigint;
            BEGIN
                SELECT status, tokens_spent, payer_user_id INTO c FROM checkouts WHERE id = p_checkout;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'token redeem names checkout %, which does not exist', p_checkout
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT count(*), min(id::text)::uuid INTO v_entries, v_entry FROM journal_entries
                 WHERE book = 'reward_tokens' AND kind = 'checkout_settled' AND source_type = 'checkout' AND source_id = p_checkout;
                IF v_entries > 0 AND c.status NOT IN ('paid','free','partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'token redeem for checkout %, which is % (tokens are redeemed only when it is paid or free)', p_checkout, c.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF c.tokens_spent = 0 THEN
                    IF v_entries > 0 THEN
                        RAISE EXCEPTION 'checkout % spent no tokens but has a token redeem entry', p_checkout
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN;
                END IF;
                IF v_entries <> 1 THEN
                    RAISE EXCEPTION 'checkout % spent % tokens but has % token redeem entries (exactly 1 needed)', p_checkout, c.tokens_spent, v_entries
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT coalesce(sum(l.debit_amount) FILTER (WHERE a.owner_id = c.payer_user_id), 0),
                       count(*) FILTER (WHERE l.debit_amount > 0 AND a.owner_id IS DISTINCT FROM c.payer_user_id)
                  INTO v_payer_debit, v_other_debits
                  FROM journal_lines l JOIN ledger_accounts a ON a.id = l.account_id
                 WHERE l.entry_id = v_entry AND a.code = 'T2000-user-tokens';
                IF v_other_debits > 0 OR v_payer_debit <> c.tokens_spent THEN
                    RAISE EXCEPTION 'checkout % spent % tokens but its redeem entry takes % from the payer''s T2000 (and % line(s) from other users)', p_checkout, c.tokens_spent, v_payer_debit, v_other_debits
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            -- R1: an expiry is the one token_expire entry of an expired lot, made in the transaction that expired it,
            -- taking from the lot owner's T2000 exactly what the lot held.
            CREATE OR REPLACE FUNCTION perks_assert_lot_expiry(p_lot uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                l record;
                e record;
                v_owner_debit bigint;
                v_other_debits bigint;
            BEGIN
                SELECT user_id, expired_tokens, expired_at INTO l FROM token_lots WHERE id = p_lot;
                IF NOT FOUND OR l.expired_tokens IS NULL THEN
                    RAISE EXCEPTION 'token expiry names lot %, which was not expired', p_lot
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT id, created_at INTO e FROM journal_entries
                 WHERE book = 'reward_tokens' AND kind = 'token_expire' AND source_type = 'token_lot' AND source_id = p_lot;
                IF NOT FOUND THEN
                    RAISE EXCEPTION 'lot % expired % tokens but has no token_expire entry', p_lot, l.expired_tokens
                        USING ERRCODE = 'check_violation';
                END IF;
                IF e.created_at IS DISTINCT FROM l.expired_at THEN
                    RAISE EXCEPTION 'lot %: its token_expire entry was not made in the transaction that expired it', p_lot
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT coalesce(sum(jl.debit_amount) FILTER (WHERE a.owner_id = l.user_id), 0),
                       count(*) FILTER (WHERE jl.debit_amount > 0 AND a.owner_id IS DISTINCT FROM l.user_id)
                  INTO v_owner_debit, v_other_debits
                  FROM journal_lines jl JOIN ledger_accounts a ON a.id = jl.account_id
                 WHERE jl.entry_id = e.id AND a.code = 'T2000-user-tokens';
                IF v_other_debits > 0 OR v_owner_debit <> l.expired_tokens THEN
                    RAISE EXCEPTION 'lot % expired % tokens but its token_expire entry takes % from the owner''s T2000 (and % line(s) from other users)', p_lot, l.expired_tokens, v_owner_debit, v_other_debits
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            -- Security review 13 Dec: the re-issue lots of ALL refunds of one checkout never pass the tokens it spent (the
            -- cap per refund alone let several refunds together mint more). A no-op UPDATE of the checkout row first, not
            -- only a lock (repo CLAUDE.md): two re-issues on two refunds of one checkout serialise, and at REPEATABLE READ
            -- the later one gets a serialization error. Every lot counts, whatever its refund's status now.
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

            -- R1: a lot is backed by its own entry, of the right kind, for its own cause, for exactly its amount.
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
            CREATE TRIGGER token_lots_guard BEFORE INSERT OR UPDATE ON token_lots
                FOR EACH ROW EXECUTE FUNCTION token_lots_guard();
            CREATE TRIGGER token_lots_no_delete BEFORE DELETE ON token_lots
                FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
            CREATE TRIGGER token_lots_no_truncate BEFORE TRUNCATE ON token_lots
                FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();

            CREATE OR REPLACE FUNCTION token_lots_book_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    PERFORM perks_assert_lot_cause(NEW.id);
                ELSIF NEW.expired_tokens IS NOT NULL AND OLD.expired_tokens IS NULL THEN
                    PERFORM perks_assert_lot_expiry(NEW.id);
                END IF;
                PERFORM perks_assert_token_totals(NEW.user_id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER token_lots_book_check AFTER INSERT OR UPDATE ON token_lots
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION token_lots_book_check();

            -- R1 from the journal side: every T2000 line has its cause.
            CREATE OR REPLACE FUNCTION journal_lines_token_book_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                a record;
                e record;
                v_owner uuid;
            BEGIN
                SELECT code, owner_type, owner_id INTO a FROM ledger_accounts WHERE id = NEW.account_id;
                IF a.code IS DISTINCT FROM 'T2000-user-tokens' THEN
                    RETURN NULL;
                END IF;
                IF a.owner_type IS DISTINCT FROM 'user' THEN
                    RAISE EXCEPTION 'journal line %: T2000 user tokens are held on a user''s account only', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                SELECT id, kind, source_type, source_id INTO e FROM journal_entries WHERE id = NEW.entry_id;
                IF NEW.credit_amount > 0 THEN
                    IF NOT EXISTS (SELECT 1 FROM token_lots WHERE earned_entry_id = e.id AND user_id = a.owner_id) THEN
                        RAISE EXCEPTION 'journal entry % (%) credits % tokens to user % with no token lot', e.id, e.kind, NEW.credit_amount, a.owner_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF e.kind = 'checkout_settled' AND e.source_type = 'checkout' THEN
                    PERFORM perks_assert_checkout_redeem(e.source_id);
                    SELECT payer_user_id INTO v_owner FROM checkouts WHERE id = e.source_id;
                    IF v_owner IS DISTINCT FROM a.owner_id THEN
                        RAISE EXCEPTION 'journal entry %: a redeem takes tokens from the payer of checkout %, not user %', e.id, e.source_id, a.owner_id
                            USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF e.kind = 'token_expire' AND e.source_type = 'token_lot' THEN
                    PERFORM perks_assert_lot_expiry(e.source_id);
                ELSE
                    RAISE EXCEPTION 'journal entry % (% from %) takes % tokens from user %: a T2000 debit is only a checkout redeem or a lot expiry', e.id, e.kind, e.source_type, NEW.debit_amount, a.owner_id
                        USING ERRCODE = 'check_violation';
                END IF;
                PERFORM perks_assert_token_totals(a.owner_id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER journal_lines_token_book_check AFTER INSERT ON journal_lines
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION journal_lines_token_book_check();

            CREATE OR REPLACE FUNCTION checkouts_token_redeem_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM perks_assert_checkout_redeem(NEW.id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER checkouts_token_redeem_check_insert AFTER INSERT ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.status IN ('paid','free'))
                EXECUTE FUNCTION checkouts_token_redeem_check();
            CREATE CONSTRAINT TRIGGER checkouts_token_redeem_check AFTER UPDATE OF status ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.status IN ('paid','free') AND OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION checkouts_token_redeem_check();

            -- Security review 13 Dec, the refund side of the re-issue caps (WP-04's refunds_money_guard caps money and
            -- wallet, not the token release). The live refunds of a checkout never release more token discount than it
            -- had. AFTER, not deferrable; a no-op UPDATE of the checkout row first, so two refunds of one checkout
            -- serialise (refunds_money_guard runs first, by name, and makes the same UPDATE).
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

            -- Security review 13 Dec (belt and braces): a refund that re-issued tokens never becomes rejected or failed.
            -- A re-issue needs a succeeded refund, and WP-04 keeps succeeded final, so this guards the window inside one
            -- transaction (lot written, refund then failed) and any later change to the WP-04 status machine.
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

            CREATE TABLE loyalty_tiers (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                key text NOT NULL,
                name_en text NOT NULL,
                name_bn text NOT NULL,
                measure text NOT NULL,
                threshold bigint NOT NULL,
                discount_bp integer NOT NULL,
                max_discount_taka bigint NULL,
                applies_to text[] NOT NULL,
                sort smallint NOT NULL,
                valid_from timestamptz(6) NOT NULL,
                valid_to timestamptz(6) NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT loyalty_tiers_key_unique UNIQUE (key),
                CONSTRAINT loyalty_tiers_measure_check CHECK (measure IN ('spend_taka','paid_consults')),
                CONSTRAINT loyalty_tiers_threshold_check CHECK (threshold > 0),
                CONSTRAINT loyalty_tiers_discount_bp_check CHECK (discount_bp BETWEEN 0 AND 10000),
                CONSTRAINT loyalty_tiers_max_discount_taka_check CHECK (max_discount_taka IS NULL OR max_discount_taka >= 0),
                -- Decision 8: never fee_difference, wallet_topup or dues (spec).
                CONSTRAINT loyalty_tiers_applies_to_check CHECK (cardinality(applies_to) > 0
                    AND array_position(applies_to, NULL) IS NULL
                    AND applies_to <@ ARRAY['booking','doctor_chat','package','plan','service_order']::text[]),
                CONSTRAINT loyalty_tiers_valid_range_check CHECK (valid_to IS NULL OR valid_to > valid_from)
            );
            CREATE UNIQUE INDEX loyalty_tiers_active_measure_threshold_unique ON loyalty_tiers (measure, threshold) WHERE is_active;

            -- R13: checkouts pin the tier, so its terms never change; a new term is a new tier.
            CREATE OR REPLACE FUNCTION loyalty_tiers_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.id, NEW.key, NEW.measure, NEW.threshold, NEW.discount_bp, NEW.max_discount_taka, NEW.applies_to, NEW.valid_from)
                   IS DISTINCT FROM
                   (OLD.id, OLD.key, OLD.measure, OLD.threshold, OLD.discount_bp, OLD.max_discount_taka, OLD.applies_to, OLD.valid_from) THEN
                    RAISE EXCEPTION 'loyalty tier %: its terms never change (only names, sort, valid_to and is_active); a new term is a new tier', OLD.key
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER loyalty_tiers_guard BEFORE UPDATE ON loyalty_tiers
                FOR EACH ROW EXECUTE FUNCTION loyalty_tiers_guard();

            CREATE TABLE loyalty_status (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                spend_taka_window bigint NOT NULL DEFAULT 0,
                paid_consults_window integer NOT NULL DEFAULT 0,
                tier_id uuid NULL,
                computed_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT loyalty_status_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT loyalty_status_tier_id_foreign FOREIGN KEY (tier_id) REFERENCES loyalty_tiers (id) ON DELETE RESTRICT,
                CONSTRAINT loyalty_status_user_id_unique UNIQUE (user_id),
                CONSTRAINT loyalty_status_spend_taka_window_check CHECK (spend_taka_window >= 0),
                CONSTRAINT loyalty_status_paid_consults_window_check CHECK (paid_consults_window >= 0)
            );
            -- Q: admin tier report.
            CREATE INDEX loyalty_status_tier_id_index ON loyalty_status (tier_id);

            CREATE OR REPLACE FUNCTION loyalty_status_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.user_id IS DISTINCT FROM OLD.user_id THEN
                    RAISE EXCEPTION 'loyalty status %: the user never changes', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                -- Decision 8: a late recompute never overwrites a newer one.
                IF NEW.computed_at < OLD.computed_at THEN
                    RAISE EXCEPTION 'loyalty status of user %: computed_at only moves forward (% is older than %)', OLD.user_id, NEW.computed_at, OLD.computed_at
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER loyalty_status_guard BEFORE UPDATE ON loyalty_status
                FOR EACH ROW EXECUTE FUNCTION loyalty_status_guard();
            CREATE TRIGGER loyalty_status_no_delete BEFORE DELETE ON loyalty_status
                FOR EACH ROW EXECUTE FUNCTION perks_refuse_delete();
            CREATE TRIGGER loyalty_status_no_truncate BEFORE TRUNCATE ON loyalty_status
                FOR EACH STATEMENT EXECUTE FUNCTION perks_refuse_delete();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS loyalty_status;
            DROP TABLE IF EXISTS loyalty_tiers;
            DROP TRIGGER IF EXISTS refunds_reissue_final_guard ON refunds;
            DROP TRIGGER IF EXISTS refunds_token_release_guard ON refunds;
            DROP TRIGGER IF EXISTS checkouts_token_redeem_check ON checkouts;
            DROP TRIGGER IF EXISTS checkouts_token_redeem_check_insert ON checkouts;
            DROP TRIGGER IF EXISTS journal_lines_token_book_check ON journal_lines;
            DROP TABLE IF EXISTS token_lots;
            DROP TABLE IF EXISTS token_earn_rules;
            DROP FUNCTION IF EXISTS loyalty_status_guard();
            DROP FUNCTION IF EXISTS loyalty_tiers_guard();
            DROP FUNCTION IF EXISTS checkouts_token_redeem_check();
            DROP FUNCTION IF EXISTS journal_lines_token_book_check();
            DROP FUNCTION IF EXISTS token_lots_book_check();
            DROP FUNCTION IF EXISTS token_lots_guard();
            DROP FUNCTION IF EXISTS perks_assert_lot_cause(uuid);
            DROP FUNCTION IF EXISTS perks_assert_checkout_reissue(uuid);
            DROP FUNCTION IF EXISTS refunds_reissue_final_guard();
            DROP FUNCTION IF EXISTS refunds_token_release_guard();
            DROP FUNCTION IF EXISTS perks_assert_lot_expiry(uuid);
            DROP FUNCTION IF EXISTS perks_assert_checkout_redeem(uuid);
            DROP FUNCTION IF EXISTS perks_assert_token_totals(uuid);
            DROP FUNCTION IF EXISTS token_earn_rules_guard();
            SQL);
    }
};
