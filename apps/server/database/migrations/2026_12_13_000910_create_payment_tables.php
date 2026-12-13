<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M08 money in and back (spec/02 section 9; FR-PAY-01, 03, 09, 11; RT-02, RT-09, RT-45; CR-08):
 * payments, payment_events (APPEND-ONLY), refunds, patient_dues, and the checkouts re-check of plan R1.
 *
 * payments
 * - Spec CHECKs, tran_id UNIQUE. UNIQUE (id, checkout_id) is the target of the refunds and invoices composite FKs
 *   (plan decision 4). journal_entry_id UNIQUE (plan R5: one posting per payment).
 * - payments_guard (extra, keeps the R1 caps true from the payment side): tran_id, checkout_id, gateway and
 *   currency never change; once paid, amount_taka and late_after_hold are frozen and the status only moves
 *   paid -> partially_refunded -> refunded (paid -> refunded allowed); partially_refunded / refunded are reached
 *   only from paid. A not-yet-paid payment may still become paid (a late IPN after the timeout job, RT-09).
 * - Extra CHECK: a paid (or refunded) payment has paid_at.
 *
 * refunds (plan decision 8, review items R1 and R7)
 * - Spec CHECKs, plus R1: cash needs a payment; a wallet refund carries no cash; a fee_difference refund goes to
 *   the wallet. Extra: a succeeded refund has completed_at.
 * - R7: new column cause_ref uuid NULL (spec change): what the automatic rule refunds for. An automatic reason
 *   needs it; the same automatic cause is refunded at most once while live (partial UNIQUE). Human reasons
 *   ('complaint', 'admin') may repeat, with or without a cause_ref.
 * - Composite FK (payment_id, checkout_id) -> payments (id, checkout_id): the payment belongs to the checkout.
 *   UNIQUE (id, checkout_id) is the target of the invoices composite FK. journal_entry_id UNIQUE (R5).
 * - refunds_status_guard: requested -> approved | rejected; approved -> initiated | rejected;
 *   initiated -> succeeded | failed; succeeded, failed and rejected are final (a failed refund is retried as a NEW
 *   row). Once the status has left 'requested', the amounts, fraction, released parts, clawback account,
 *   destination, payment, checkout, reason and cause are frozen.
 * - refunds_money_guard (AFTER, not deferrable): makes a no-op UPDATE of the checkout row first (WP-03 lesson: a
 *   lock-only guard fails at REPEATABLE READ), then refuses if the live refunds (requested, approved, initiated,
 *   succeeded) of the checkout pass money_paid_taka, if their wallet parts pass wallet_used_taka, or, for a live
 *   refund with cash, if the payment is not paid / partially_refunded / refunded or the live cash on that payment
 *   passes its amount.
 * - checkouts_refund_cover_guard: the same sums re-checked when money_paid_taka or wallet_used_taka of a checkout
 *   changes (the checkout UPDATE itself holds the row lock the refund guard takes).
 * - refunds_delete_guard (extra): a refund that moved or is moving money ('initiated', 'succeeded') is never
 *   deleted, and TRUNCATE is refused: either would free its share of the money paid for a second refund.
 * - requested_by / approved_by -> users SET NULL (plan decision 3).
 *
 * patient_dues (R6, R9)
 * - booking_intervention_id points at a WP-05 table: plain uuid, UNIQUE (plan decision 1).
 * - Composite FK (paid_checkout_id, person_id) -> checkouts (id, person_id): a due is paid in a checkout of the
 *   same person. The (booking_id, person_id) -> bookings composite FK is the lead's (001100); booking_id gets its
 *   plain FK here. raised_entry_id and settled_entry_id are each UNIQUE (R5) and never the same entry.
 * - patient_dues_guard (extra): status moves only open -> paid | waived; who, what and how much never change;
 *   paid_checkout_id is frozen once paid. Paying a due in a checkout makes a no-op UPDATE of that checkout row,
 *   so a due paid in a checkout that is being settled at the same moment is serialised with it.
 * - patient_dues_settle_check (deferred): a due paid in an already settled checkout re-runs the dues sum of
 *   that checkout (the checkout side runs it when the checkout settles, migration 000900).
 * - The waived CHECK reads a NULL reason as length 0 (spec/02's wording accepts a waiver with no reason).
 * - waived_by -> users SET NULL (plan decision 3); a waived due needs it (spec CHECK), so in practice the user
 *   delete is refused. Accepted: users are tombstoned, never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE payments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                checkout_id uuid NOT NULL,
                amount_taka bigint NOT NULL,
                currency char(3) NOT NULL,
                gateway text NOT NULL,
                method text NULL,
                late_after_hold boolean NOT NULL DEFAULT false,
                tran_id text NOT NULL,
                gateway_val_id text NULL,
                gateway_bank_tran_id text NULL,
                card_brand text NULL,
                status text NOT NULL,
                paid_at timestamptz(6) NULL,
                validated_at timestamptz(6) NULL,
                gateway_fee_taka bigint NULL,
                journal_entry_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT payments_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
                CONSTRAINT payments_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT payments_tran_id_unique UNIQUE (tran_id),
                CONSTRAINT payments_journal_entry_id_unique UNIQUE (journal_entry_id),
                CONSTRAINT payments_id_checkout_unique UNIQUE (id, checkout_id),
                CONSTRAINT payments_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT payments_currency_check CHECK (currency = 'BDT'),
                CONSTRAINT payments_gateway_check CHECK (gateway IN ('sslcommerz')),
                CONSTRAINT payments_status_check CHECK (status IN
                    ('initiated','pending','paid','failed','cancelled','expired','refunded','partially_refunded')),
                CONSTRAINT payments_gateway_fee_taka_check CHECK (gateway_fee_taka >= 0),
                CONSTRAINT payments_paid_at_check CHECK (status NOT IN ('paid','partially_refunded','refunded') OR paid_at IS NOT NULL)
            );
            CREATE INDEX payments_checkout_id_index ON payments (checkout_id);
            -- Q: payment timeout job.
            CREATE INDEX payments_timeout_index ON payments (status, created_at) WHERE status IN ('initiated','pending');

            CREATE OR REPLACE FUNCTION payments_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.tran_id, NEW.checkout_id, NEW.gateway, NEW.currency)
                   IS DISTINCT FROM (OLD.tran_id, OLD.checkout_id, OLD.gateway, OLD.currency) THEN
                    RAISE EXCEPTION 'payment %: tran_id, checkout, gateway and currency never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status IN ('paid','partially_refunded','refunded') THEN
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                        (OLD.status = 'paid' AND NEW.status IN ('partially_refunded','refunded'))
                        OR (OLD.status = 'partially_refunded' AND NEW.status = 'refunded')) THEN
                        RAISE EXCEPTION 'payment % is %: its status may not move to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF (NEW.amount_taka, NEW.late_after_hold) IS DISTINCT FROM (OLD.amount_taka, OLD.late_after_hold) THEN
                        RAISE EXCEPTION 'payment % is %: amount and late_after_hold are frozen', OLD.id, OLD.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                ELSIF NEW.status IN ('partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'payment % was never paid (status %) and cannot become %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                -- Verifier round 3: refunds of a late payment leave the checkout cap, so the flag never changes once a live
                -- refund names the payment. The no-op UPDATE takes the checkout row lock the refund guard takes, so a
                -- refund racing this change waits and then sees it (and this sees a committed refund).
                IF NEW.late_after_hold IS DISTINCT FROM OLD.late_after_hold THEN
                    UPDATE checkouts SET updated_at = updated_at WHERE id = OLD.checkout_id;
                    IF EXISTS (SELECT 1 FROM refunds WHERE payment_id = OLD.id
                               AND status IN ('requested','approved','initiated','succeeded')) THEN
                        RAISE EXCEPTION 'payment %: late_after_hold is frozen while a refund names it', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payments_guard BEFORE UPDATE ON payments
                FOR EACH ROW EXECUTE FUNCTION payments_guard();

            -- Verifier round 1: plain paid payments never add up past the basket total. A second gateway payment
            -- (double IPN, late after the hold) is recorded with late_after_hold and refunded in full (RT-09).
            -- The no-op UPDATE of the checkout serialises two payments and the settle (repo CLAUDE.md).
            CREATE OR REPLACE FUNCTION payments_total_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_total bigint;
                v_paid bigint;
            BEGIN
                IF TG_OP = 'INSERT' AND NEW.status IN ('partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'a payment is created %: it reaches the refund statuses only from paid', NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status NOT IN ('paid','partially_refunded','refunded') OR NEW.late_after_hold THEN
                    RETURN NEW;
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.status IN ('paid','partially_refunded','refunded') AND NOT OLD.late_after_hold THEN
                    RETURN NEW;
                END IF;
                UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id RETURNING total_taka INTO v_total;
                SELECT coalesce(sum(amount_taka), 0) INTO v_paid FROM payments
                    WHERE checkout_id = NEW.checkout_id AND id <> NEW.id
                      AND status IN ('paid','partially_refunded','refunded') AND NOT late_after_hold;
                IF v_paid + NEW.amount_taka > v_total THEN
                    RAISE EXCEPTION 'payment % would bring the paid payments of checkout % to % taka, past its total % taka: it must be marked late_after_hold',
                        NEW.id, NEW.checkout_id, v_paid + NEW.amount_taka, v_total USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payments_total_guard BEFORE INSERT OR UPDATE OF status, late_after_hold, amount_taka ON payments
                FOR EACH ROW EXECUTE FUNCTION payments_total_guard();

            CREATE OR REPLACE FUNCTION payments_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'payments: TRUNCATE refused (gateway records of money)' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status IN ('paid','partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'payment % is %: it received money and is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER payments_delete_guard BEFORE DELETE ON payments
                FOR EACH ROW EXECUTE FUNCTION payments_delete_guard();
            CREATE TRIGGER payments_no_truncate BEFORE TRUNCATE ON payments
                FOR EACH STATEMENT EXECUTE FUNCTION payments_delete_guard();

            CREATE TABLE payment_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                payment_id uuid NULL,
                source text NOT NULL,
                payload jsonb NOT NULL,
                signature_ok boolean NULL,
                received_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT payment_events_payment_id_foreign FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE RESTRICT,
                CONSTRAINT payment_events_source_check CHECK (source IN ('ipn','return_url','validation','status_query','refund_api'))
            );
            -- Q: a payment's gateway log (also serves the payment_id foreign key).
            CREATE INDEX payment_events_payment_index ON payment_events (payment_id, received_at);
            CREATE TRIGGER payment_events_append_only BEFORE UPDATE OR DELETE ON payment_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER payment_events_no_truncate BEFORE TRUNCATE ON payment_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            CREATE TABLE refunds (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                checkout_id uuid NOT NULL,
                payment_id uuid NULL,
                amount_taka bigint NOT NULL,
                cash_taka bigint NOT NULL,
                wallet_taka bigint NOT NULL,
                fraction_bp integer NOT NULL,
                coupon_released_taka bigint NOT NULL,
                token_released_taka bigint NOT NULL,
                doctor_clawback_taka bigint NOT NULL,
                platform_part_taka bigint NOT NULL,
                clawback_account text NULL,
                destination text NOT NULL,
                reason_code text NOT NULL,
                cause_ref uuid NULL,
                rule_snapshot jsonb NOT NULL,
                status text NOT NULL,
                requested_by uuid NULL,
                approved_by uuid NULL,
                gateway_refund_ref text NULL,
                journal_entry_id uuid NULL,
                completed_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT refunds_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
                CONSTRAINT refunds_payment_checkout_foreign FOREIGN KEY (payment_id, checkout_id)
                    REFERENCES payments (id, checkout_id) ON DELETE RESTRICT,
                CONSTRAINT refunds_requested_by_foreign FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT refunds_approved_by_foreign FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT refunds_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT refunds_journal_entry_id_unique UNIQUE (journal_entry_id),
                CONSTRAINT refunds_id_checkout_unique UNIQUE (id, checkout_id),
                CONSTRAINT refunds_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT refunds_cash_taka_check CHECK (cash_taka >= 0),
                CONSTRAINT refunds_wallet_taka_check CHECK (wallet_taka >= 0),
                CONSTRAINT refunds_parts_check CHECK (cash_taka + wallet_taka = amount_taka),
                CONSTRAINT refunds_fraction_bp_check CHECK (fraction_bp BETWEEN 1 AND 10000),
                CONSTRAINT refunds_coupon_released_taka_check CHECK (coupon_released_taka >= 0),
                CONSTRAINT refunds_token_released_taka_check CHECK (token_released_taka >= 0),
                CONSTRAINT refunds_doctor_clawback_taka_check CHECK (doctor_clawback_taka >= 0),
                CONSTRAINT refunds_platform_part_taka_check CHECK (platform_part_taka >= 0),
                CONSTRAINT refunds_clawback_account_check CHECK (clawback_account IN ('pending','available')),
                CONSTRAINT refunds_destination_check CHECK (destination IN ('original_method','wallet')),
                CONSTRAINT refunds_reason_code_check CHECK (reason_code IN ('doctor_no_show','patient_cancel','reschedule_rule',
                    'call_not_enough','fee_difference','instant_queue_timeout','hold_expired_paid','consent_refused',
                    'unable_to_complete','complaint','admin')),
                CONSTRAINT refunds_status_check CHECK (status IN ('requested','approved','initiated','succeeded','failed','rejected')),
                -- Plan R1.
                CONSTRAINT refunds_cash_needs_payment_check CHECK (cash_taka = 0 OR payment_id IS NOT NULL),
                CONSTRAINT refunds_wallet_no_cash_check CHECK (destination <> 'wallet' OR cash_taka = 0),
                CONSTRAINT refunds_fee_difference_wallet_check CHECK (reason_code <> 'fee_difference' OR destination = 'wallet'),
                -- Plan R7: an automatic refund names the thing it refunds for.
                CONSTRAINT refunds_cause_ref_check CHECK (reason_code IN ('complaint','admin') OR cause_ref IS NOT NULL),
                CONSTRAINT refunds_completed_at_check CHECK (status <> 'succeeded' OR completed_at IS NOT NULL)
            );
            -- Plan R7 (amends decision 8): the same automatic cause is refunded at most once while live; a failed or
            -- rejected one may be followed by a new row. Human reasons may repeat.
            CREATE UNIQUE INDEX refunds_one_live_per_cause_unique ON refunds (reason_code, cause_ref)
                WHERE status NOT IN ('failed','rejected') AND reason_code NOT IN ('complaint','admin');
            -- Q: refund queue.
            CREATE INDEX refunds_queue_index ON refunds (status) WHERE status IN ('requested','approved','initiated');
            CREATE INDEX refunds_checkout_id_index ON refunds (checkout_id);
            -- Serves the composite payment FK and the cash cap sum per payment.
            CREATE INDEX refunds_payment_index ON refunds (payment_id, checkout_id);
            CREATE INDEX refunds_requested_by_index ON refunds (requested_by) WHERE requested_by IS NOT NULL;
            CREATE INDEX refunds_approved_by_index ON refunds (approved_by) WHERE approved_by IS NOT NULL;

            CREATE OR REPLACE FUNCTION refunds_status_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'requested' AND NEW.status IN ('approved','rejected'))
                    OR (OLD.status = 'approved' AND NEW.status IN ('initiated','rejected'))
                    OR (OLD.status = 'initiated' AND NEW.status IN ('succeeded','failed'))) THEN
                    RAISE EXCEPTION 'refund % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'requested' AND
                   (NEW.amount_taka, NEW.cash_taka, NEW.wallet_taka, NEW.fraction_bp, NEW.coupon_released_taka,
                    NEW.token_released_taka, NEW.doctor_clawback_taka, NEW.platform_part_taka, NEW.clawback_account,
                    NEW.destination, NEW.payment_id, NEW.checkout_id, NEW.reason_code, NEW.cause_ref)
                   IS DISTINCT FROM
                   (OLD.amount_taka, OLD.cash_taka, OLD.wallet_taka, OLD.fraction_bp, OLD.coupon_released_taka,
                    OLD.token_released_taka, OLD.doctor_clawback_taka, OLD.platform_part_taka, OLD.clawback_account,
                    OLD.destination, OLD.payment_id, OLD.checkout_id, OLD.reason_code, OLD.cause_ref) THEN
                    RAISE EXCEPTION 'refund % is %: its amounts, destination, payment, checkout and cause are frozen', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE OR REPLACE FUNCTION refunds_insert_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- An unknown status falls through to refunds_status_check.
                IF NEW.status IN ('approved','initiated','succeeded','failed','rejected') THEN
                    RAISE EXCEPTION 'a refund is created requested, not %: every later status goes through the status machine', NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER refunds_insert_guard BEFORE INSERT ON refunds
                FOR EACH ROW EXECUTE FUNCTION refunds_insert_guard();
            CREATE TRIGGER refunds_status_guard BEFORE UPDATE ON refunds
                FOR EACH ROW EXECUTE FUNCTION refunds_status_guard();

            CREATE OR REPLACE FUNCTION refunds_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'refunds: TRUNCATE refused (a refund that moved money is never removed)'
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status IN ('initiated','succeeded') THEN
                    RAISE EXCEPTION 'refund % is %: it moved money and is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            CREATE TRIGGER refunds_delete_guard BEFORE DELETE ON refunds
                FOR EACH ROW EXECUTE FUNCTION refunds_delete_guard();
            CREATE TRIGGER refunds_no_truncate BEFORE TRUNCATE ON refunds
                FOR EACH STATEMENT EXECUTE FUNCTION refunds_delete_guard();

            -- Sums of the live refunds of one checkout, used by both money guards below.
            CREATE OR REPLACE FUNCTION refunds_assert_covered(p_checkout uuid, p_money_paid bigint, p_wallet_used bigint) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                v_amount bigint;
                v_wallet bigint;
            BEGIN
                -- A refund of a late_after_hold payment (RT-09, double IPN) gives back that payment's own money: it is
                -- capped by the payment (all cash, see refunds_money_guard), not by the basket (verifier round 2).
                SELECT coalesce(sum(r.amount_taka) FILTER (WHERE p.late_after_hold IS NOT TRUE), 0), coalesce(sum(r.wallet_taka), 0)
                    INTO v_amount, v_wallet
                    FROM refunds r LEFT JOIN payments p ON p.id = r.payment_id
                    WHERE r.checkout_id = p_checkout AND r.status IN ('requested','approved','initiated','succeeded');
                IF v_amount > p_money_paid THEN
                    RAISE EXCEPTION 'refunds of checkout % would give back % taka, more than the % taka paid', p_checkout, v_amount, p_money_paid
                        USING ERRCODE = 'check_violation';
                END IF;
                IF v_wallet > p_wallet_used THEN
                    RAISE EXCEPTION 'refunds of checkout % would put % taka back in the wallet, more than the % taka of wallet used', p_checkout, v_wallet, p_wallet_used
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION refunds_money_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                c record;
                p record;
                v_cash bigint;
            BEGIN
                -- A no-op UPDATE, not only a lock: a second refund (or a money_paid change) of this checkout waits for
                -- this transaction, and at REPEATABLE READ the later one gets a serialization error (repo CLAUDE.md).
                UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id
                    RETURNING money_paid_taka, wallet_used_taka INTO c;
                IF NOT FOUND THEN
                    RETURN NULL; -- the checkout FK reports it
                END IF;
                PERFORM refunds_assert_covered(NEW.checkout_id, c.money_paid_taka, c.wallet_used_taka);

                -- A refund on a late payment is all cash back to that payment, so it can never escape both caps.
                IF NEW.payment_id IS NOT NULL AND NEW.status IN ('requested','approved','initiated','succeeded')
                   AND EXISTS (SELECT 1 FROM payments WHERE id = NEW.payment_id AND late_after_hold)
                   AND NEW.cash_taka IS DISTINCT FROM NEW.amount_taka THEN
                    RAISE EXCEPTION 'refund % is on late payment %: it must be all cash back to that payment', NEW.id, NEW.payment_id
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.cash_taka > 0 AND NEW.status IN ('requested','approved','initiated','succeeded') THEN
                    -- The payment belongs to this checkout (composite FK), so the checkout row lock above also
                    -- serialises two cash refunds of one payment.
                    SELECT status, amount_taka INTO p FROM payments WHERE id = NEW.payment_id;
                    IF NOT FOUND THEN
                        RETURN NULL; -- the payment FK reports it
                    END IF;
                    IF p.status NOT IN ('paid','partially_refunded','refunded') THEN
                        RAISE EXCEPTION 'refund % gives cash back on payment %, which is % (not paid)', NEW.id, NEW.payment_id, p.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    SELECT coalesce(sum(cash_taka), 0) INTO v_cash FROM refunds
                        WHERE payment_id = NEW.payment_id AND status IN ('requested','approved','initiated','succeeded');
                    IF v_cash > p.amount_taka THEN
                        RAISE EXCEPTION 'refunds of payment % would give back % taka in cash, more than its % taka', NEW.payment_id, v_cash, p.amount_taka
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER refunds_money_guard
                AFTER INSERT OR UPDATE OF status, amount_taka, cash_taka, wallet_taka, checkout_id, payment_id ON refunds
                FOR EACH ROW EXECUTE FUNCTION refunds_money_guard();

            -- Plan R1, the checkout side: money paid and wallet used never drop below what live refunds give back.
            CREATE OR REPLACE FUNCTION checkouts_refund_cover_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM refunds_assert_covered(NEW.id, NEW.money_paid_taka, NEW.wallet_used_taka);
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER checkouts_refund_cover_guard AFTER UPDATE OF money_paid_taka, wallet_used_taka ON checkouts
                FOR EACH ROW
                WHEN (NEW.money_paid_taka < OLD.money_paid_taka OR NEW.wallet_used_taka < OLD.wallet_used_taka)
                EXECUTE FUNCTION checkouts_refund_cover_guard();

            CREATE TABLE patient_dues (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                person_id uuid NOT NULL,
                payer_user_id uuid NOT NULL,
                booking_intervention_id uuid NOT NULL,
                booking_id uuid NOT NULL,
                amount_taka bigint NOT NULL,
                status text NOT NULL,
                raised_entry_id uuid NOT NULL,
                paid_checkout_id uuid NULL,
                settled_entry_id uuid NULL,
                waived_by uuid NULL,
                waive_reason text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT patient_dues_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_payer_user_id_foreign FOREIGN KEY (payer_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_raised_entry_id_foreign FOREIGN KEY (raised_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_paid_checkout_foreign FOREIGN KEY (paid_checkout_id, person_id)
                    REFERENCES checkouts (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_settled_entry_id_foreign FOREIGN KEY (settled_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT patient_dues_waived_by_foreign FOREIGN KEY (waived_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT patient_dues_booking_intervention_id_unique UNIQUE (booking_intervention_id),
                CONSTRAINT patient_dues_raised_entry_id_unique UNIQUE (raised_entry_id),
                CONSTRAINT patient_dues_settled_entry_id_unique UNIQUE (settled_entry_id),
                CONSTRAINT patient_dues_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT patient_dues_status_check CHECK (status IN ('open','paid','waived')),
                CONSTRAINT patient_dues_paid_checkout_check CHECK (status <> 'paid' OR paid_checkout_id IS NOT NULL),
                -- coalesce: spec/02's char_length(waive_reason) >= 5 is unknown (so accepted) when the reason is NULL.
                CONSTRAINT patient_dues_waived_check CHECK (status <> 'waived'
                    OR (waived_by IS NOT NULL AND coalesce(char_length(waive_reason), 0) >= 5)),
                CONSTRAINT patient_dues_two_entries_check CHECK (settled_entry_id IS DISTINCT FROM raised_entry_id)
            );
            -- Q: open dues at the next booking's quote.
            CREATE INDEX patient_dues_open_index ON patient_dues (person_id) WHERE status = 'open';
            -- Q: finance dues list.
            CREATE INDEX patient_dues_status_index ON patient_dues (status, created_at);
            -- Full index for the persons RESTRICT check and the composite checkout FK's person side.
            CREATE INDEX patient_dues_person_index ON patient_dues (person_id, created_at DESC);
            CREATE INDEX patient_dues_payer_user_id_index ON patient_dues (payer_user_id);
            -- Also serves the lead's (booking_id, person_id) -> bookings composite FK (001100).
            CREATE INDEX patient_dues_booking_index ON patient_dues (booking_id, person_id);
            -- Serves the composite FK and the dues sum per checkout.
            CREATE INDEX patient_dues_paid_checkout_index ON patient_dues (paid_checkout_id, person_id) WHERE paid_checkout_id IS NOT NULL;
            CREATE INDEX patient_dues_waived_by_index ON patient_dues (waived_by) WHERE waived_by IS NOT NULL;

            CREATE OR REPLACE FUNCTION patient_dues_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'open' AND NEW.status IN ('paid','waived')) THEN
                        RAISE EXCEPTION 'due % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF (NEW.person_id, NEW.payer_user_id, NEW.booking_intervention_id, NEW.booking_id, NEW.amount_taka, NEW.raised_entry_id)
                       IS DISTINCT FROM (OLD.person_id, OLD.payer_user_id, OLD.booking_intervention_id, OLD.booking_id, OLD.amount_taka, OLD.raised_entry_id) THEN
                        RAISE EXCEPTION 'due %: person, payer, intervention, booking, amount and raising entry never change', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status = 'paid' AND NEW.paid_checkout_id IS DISTINCT FROM OLD.paid_checkout_id THEN
                        RAISE EXCEPTION 'due % is paid: the checkout that paid it never changes', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                -- Paying a due in a checkout: lock that checkout by a no-op UPDATE, so a checkout settling at the same
                -- moment either sees this due or is seen by its deferred re-check (WP-03 lesson).
                IF NEW.status = 'paid' AND NEW.paid_checkout_id IS NOT NULL
                   AND (TG_OP = 'INSERT' OR OLD.status IS DISTINCT FROM 'paid' OR OLD.paid_checkout_id IS DISTINCT FROM NEW.paid_checkout_id) THEN
                    UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.paid_checkout_id;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER patient_dues_guard BEFORE INSERT OR UPDATE ON patient_dues
                FOR EACH ROW EXECUTE FUNCTION patient_dues_guard();

            -- Verifier round 1: a due is money owed or money paid. An open due is waived (with a reason), never
            -- deleted; a paid one is part of its checkout's settle check. Retention gets its own path (WP-13).
            CREATE OR REPLACE FUNCTION patient_dues_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'patient_dues: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                RAISE EXCEPTION 'due % is %: a due is never deleted (an open due is waived)', OLD.id, OLD.status
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER patient_dues_delete_guard BEFORE DELETE ON patient_dues
                FOR EACH ROW EXECUTE FUNCTION patient_dues_delete_guard();
            CREATE TRIGGER patient_dues_no_truncate BEFORE TRUNCATE ON patient_dues
                FOR EACH STATEMENT EXECUTE FUNCTION patient_dues_delete_guard();

            CREATE OR REPLACE FUNCTION patient_dues_settle_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM checkouts WHERE id = NEW.paid_checkout_id
                           AND status IN ('paid','free','partially_refunded','refunded')) THEN
                    PERFORM checkouts_assert_dues_paid(NEW.paid_checkout_id);
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER patient_dues_settle_check AFTER INSERT OR UPDATE OF status, paid_checkout_id ON patient_dues
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.status = 'paid')
                EXECUTE FUNCTION patient_dues_settle_check();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS patient_dues;
            DROP TRIGGER IF EXISTS checkouts_refund_cover_guard ON checkouts;
            DROP TABLE IF EXISTS refunds;
            DROP TABLE IF EXISTS payment_events;
            DROP TABLE IF EXISTS payments;
            DROP FUNCTION IF EXISTS patient_dues_delete_guard();
            DROP FUNCTION IF EXISTS patient_dues_settle_check();
            DROP FUNCTION IF EXISTS patient_dues_guard();
            DROP FUNCTION IF EXISTS checkouts_refund_cover_guard();
            DROP FUNCTION IF EXISTS refunds_money_guard();
            DROP FUNCTION IF EXISTS refunds_assert_covered(uuid, bigint, bigint);
            DROP FUNCTION IF EXISTS refunds_delete_guard();
            DROP FUNCTION IF EXISTS refunds_status_guard();
            DROP FUNCTION IF EXISTS refunds_insert_guard();
            DROP FUNCTION IF EXISTS payments_guard();
            DROP FUNCTION IF EXISTS payments_total_guard();
            DROP FUNCTION IF EXISTS payments_delete_guard();
            SQL);
    }
};
