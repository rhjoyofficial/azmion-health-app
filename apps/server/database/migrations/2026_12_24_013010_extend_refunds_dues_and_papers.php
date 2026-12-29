<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Refunds, dues, baskets, papers and the second pair of eyes (plan-WP-13, 013010; G1, G2, G4, G5, M4; decisions 5, 17, 20, 22, 26,
 * 27, 34, 44, 47).
 *
 * - Refunds: `from_payment_taka` says where the money CAME from, and the caps look at that (G1). `base_taka` is the base "as the
 *   rule". `to_send_taka` is what still stands in 2210 for this row; it may rise only while the row is `requested`, because a refund
 *   that waits for a second person has no entry yet. `gateway_refund_no` is written before the bank is called. `retry_of_id` is the
 *   try before this one. One debt has one row per basket (G5). A late payment goes back to the card, into the wallet only after a
 *   failed try (G4).
 * - Dues: `in_checkout_id` is the basket that holds one, `netted_taka` the part a refund has eaten, `owed_taka` the rest. Every
 *   reader takes `owed_taka`.
 * - Open dues are asked for where the money goes TO the bank, and once when a basket closes without the bank (G2). A basket paid by
 *   the wallet is paid, never free (M4). A booking has one living basket, a free one counts.
 * - Papers are frozen once they are issued; their numbers take the letters of the setting.
 * - `money_approvals`: two people. The trigger on `setting_changes` lets the limit itself through only with an agreement of the
 *   same transaction. People are compared by login and by the hash of the phone.
 * - `bookings.refund_reason` learns the three words that RefundDoor writes for WP-16.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::REFUNDS);
        DB::unprepared(self::DUES_AND_BASKETS);
        DB::unprepared(self::PAPERS);
        DB::unprepared(self::TWO_PEOPLE);
    }

    private const string REFUNDS = <<<'SQL'
        CREATE OR REPLACE FUNCTION users_same_person(a uuid, b uuid) RETURNS boolean
        LANGUAGE sql STABLE AS $$
            SELECT coalesce(a = b, false) OR EXISTS (SELECT 1 FROM users x JOIN users y ON y.phone_hash = x.phone_hash WHERE x.id = a AND y.id = b)
        $$;

        ALTER TABLE refunds DROP CONSTRAINT refunds_reason_code_check;
        ALTER TABLE refunds
            ADD CONSTRAINT refunds_reason_code_check CHECK (reason_code IN ('doctor_no_show','patient_cancel','reschedule_rule',
                'call_not_enough','fee_difference','instant_queue_timeout','hold_expired_paid','consent_refused',
                'unable_to_complete','complaint','admin',
                'doctor_unavailable','queue_left','office_cancel','patient_no_show','call_not_started',
                'paid_twice','held_refused','basket_changed')),
            ADD COLUMN gateway_refund_no text NULL,
            ADD COLUMN retry_of_id uuid NULL,
            ADD COLUMN debt_entry_id uuid NULL,
            ADD COLUMN booking_id uuid NULL,
            ADD COLUMN from_payment_taka bigint NULL,
            ADD COLUMN base_taka bigint NULL,
            ADD COLUMN to_send_taka bigint NULL,
            ADD COLUMN second_person_needed boolean NULL,
            ADD COLUMN next_check_at timestamptz(6) NULL,
            ADD COLUMN checks smallint NOT NULL DEFAULT 0;
        UPDATE refunds SET from_payment_taka = cash_taka, base_taka = amount_taka, second_person_needed = false,
            to_send_taka = CASE WHEN status IN ('requested','approved','initiated') THEN cash_taka ELSE 0 END,
            gateway_refund_no = CASE WHEN status = 'initiated' AND cash_taka > 0 THEN left('OLD' || replace(id::text, '-', ''), 30) END;
        SET CONSTRAINTS ALL IMMEDIATE;
        ALTER TABLE refunds
            ALTER COLUMN from_payment_taka SET NOT NULL, ALTER COLUMN base_taka SET NOT NULL,
            ALTER COLUMN to_send_taka SET NOT NULL, ALTER COLUMN second_person_needed SET NOT NULL,
            ADD CONSTRAINT refunds_from_payment_check CHECK (from_payment_taka >= 0 AND from_payment_taka BETWEEN cash_taka AND amount_taka
                AND (from_payment_taka = 0 OR payment_id IS NOT NULL) AND (destination = 'wallet' OR from_payment_taka = cash_taka)),
            ADD CONSTRAINT refunds_base_check CHECK (base_taka >= 0),
            ADD CONSTRAINT refunds_to_send_check CHECK (to_send_taka >= 0 AND to_send_taka <= cash_taka
                AND (to_send_taka = 0 OR status IN ('requested','approved','initiated'))),
            ADD CONSTRAINT refunds_gateway_no_check CHECK (coalesce(char_length(gateway_refund_no), 0) <= 30
                AND (status <> 'initiated' OR cash_taka = 0 OR gateway_refund_no IS NOT NULL)),
            ADD CONSTRAINT refunds_checks_check CHECK (checks >= 0),
            ADD CONSTRAINT refunds_gateway_no_unique UNIQUE (gateway_refund_no),
            ADD CONSTRAINT refunds_retry_of_unique UNIQUE (retry_of_id),
            ADD CONSTRAINT refunds_retry_of_id_foreign FOREIGN KEY (retry_of_id) REFERENCES refunds (id) ON DELETE RESTRICT,
            ADD CONSTRAINT refunds_debt_entry_id_foreign FOREIGN KEY (debt_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
            ADD CONSTRAINT refunds_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT;
        CREATE INDEX refunds_debt_entry_id_index ON refunds (debt_entry_id) WHERE debt_entry_id IS NOT NULL;
        CREATE INDEX refunds_booking_id_index ON refunds (booking_id) WHERE booking_id IS NOT NULL;
        -- Q: refunds to ask the bank about.
        CREATE INDEX refunds_next_check_at_index ON refunds (next_check_at) WHERE next_check_at IS NOT NULL;
        -- G5: one debt, one row per basket.
        DROP INDEX refunds_one_live_per_cause_unique;
        CREATE UNIQUE INDEX refunds_one_live_per_cause_unique ON refunds (reason_code, cause_ref, checkout_id)
            WHERE status NOT IN ('failed','rejected') AND reason_code NOT IN ('complaint','admin');

        CREATE OR REPLACE FUNCTION refunds_new_columns_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF (NEW.to_send_taka > OLD.to_send_taka AND OLD.status <> 'requested')
               OR (NEW.second_person_needed, NEW.retry_of_id) IS DISTINCT FROM (OLD.second_person_needed, OLD.retry_of_id)
               OR (OLD.gateway_refund_no IS NOT NULL AND NEW.gateway_refund_no IS DISTINCT FROM OLD.gateway_refund_no)
               OR (OLD.debt_entry_id IS NOT NULL AND NEW.debt_entry_id IS DISTINCT FROM OLD.debt_entry_id)
               OR (OLD.booking_id IS NOT NULL AND NEW.booking_id IS DISTINCT FROM OLD.booking_id)
               OR (OLD.status <> 'requested' AND (NEW.from_payment_taka, NEW.base_taka) IS DISTINCT FROM (OLD.from_payment_taka, OLD.base_taka)) THEN
                RAISE EXCEPTION 'refund %: origin, base, booking, entry, number and second person are frozen, what is still to send only falls', OLD.id
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER refunds_new_columns_guard BEFORE UPDATE ON refunds
            FOR EACH ROW EXECUTE FUNCTION refunds_new_columns_guard();

        CREATE OR REPLACE FUNCTION refunds_two_people() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_payer uuid;
        BEGIN
            SELECT payer_user_id INTO v_payer FROM checkouts WHERE id = NEW.checkout_id;
            IF NEW.reason_code IN ('complaint','admin')
               AND (users_same_person(NEW.requested_by, v_payer) OR users_same_person(NEW.approved_by, v_payer)) THEN
                RAISE EXCEPTION 'refund %: the payer neither asks for nor approves a refund by hand', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.second_person_needed AND NEW.status IN ('approved','initiated','succeeded')
               AND (NEW.requested_by IS NULL OR NEW.approved_by IS NULL OR users_same_person(NEW.approved_by, NEW.requested_by)) THEN
                RAISE EXCEPTION 'refund % needs a second person', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER refunds_two_people BEFORE INSERT OR UPDATE OF status, requested_by, approved_by, reason_code, checkout_id ON refunds
            FOR EACH ROW EXECUTE FUNCTION refunds_two_people();

        CREATE OR REPLACE FUNCTION refunds_assert_covered(p_checkout uuid, p_money_paid bigint, p_wallet_used bigint) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_amount bigint;
            v_wallet bigint;
        BEGIN
            -- A late payment gives back its own money: it is capped by the payment (refunds_money_guard), not by the basket.
            SELECT coalesce(sum(r.amount_taka), 0), coalesce(sum(r.amount_taka - r.from_payment_taka), 0) INTO v_amount, v_wallet
                FROM refunds r LEFT JOIN payments p ON p.id = r.payment_id
                WHERE r.checkout_id = p_checkout AND p.late_after_hold IS NOT TRUE AND r.status IN ('requested','approved','initiated','succeeded');
            IF v_amount > p_money_paid THEN
                RAISE EXCEPTION 'refunds of checkout % would give back % taka, more than the % taka paid', p_checkout, v_amount, p_money_paid
                    USING ERRCODE = 'check_violation';
            END IF;
            IF v_wallet > p_wallet_used THEN
                RAISE EXCEPTION 'refunds of checkout % would give back % taka of wallet money, more than the % taka of wallet used', p_checkout, v_wallet, p_wallet_used
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        CREATE OR REPLACE FUNCTION refunds_money_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            p record;
            v_back bigint;
        BEGIN
            -- A no-op UPDATE, not only a lock: a second refund of this checkout waits, and at REPEATABLE READ it gets a
            -- serialization error (repo CLAUDE.md).
            UPDATE checkouts SET updated_at = updated_at WHERE id = NEW.checkout_id
                RETURNING money_paid_taka, wallet_used_taka INTO c;
            IF NOT FOUND THEN
                RETURN NULL; -- the checkout FK reports it
            END IF;
            PERFORM refunds_assert_covered(NEW.checkout_id, c.money_paid_taka, c.wallet_used_taka);
            IF NEW.payment_id IS NULL OR NEW.status NOT IN ('requested','approved','initiated','succeeded') THEN
                RETURN NULL;
            END IF;
            SELECT status, amount_taka, late_after_hold INTO p FROM payments WHERE id = NEW.payment_id;
            IF NOT FOUND THEN
                RETURN NULL; -- the payment FK reports it
            END IF;
            IF p.late_after_hold AND (NEW.from_payment_taka <> NEW.amount_taka OR (NEW.cash_taka <> NEW.amount_taka
                AND NOT EXISTS (SELECT 1 FROM refunds WHERE payment_id = NEW.payment_id AND status = 'failed'))) THEN
                RAISE EXCEPTION 'refund % is on late payment %: all cash back to that payment, or the wallet after a failed try', NEW.id, NEW.payment_id
                    USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.from_payment_taka > 0 AND p.status NOT IN ('paid','partially_refunded','refunded') THEN
                RAISE EXCEPTION 'refund % gives cash back on payment %, which is % (not paid)', NEW.id, NEW.payment_id, p.status
                    USING ERRCODE = 'check_violation';
            END IF;
            SELECT coalesce(sum(from_payment_taka), 0) INTO v_back FROM refunds
                WHERE payment_id = NEW.payment_id AND status IN ('requested','approved','initiated','succeeded');
            IF v_back > p.amount_taka THEN
                RAISE EXCEPTION 'refunds of payment % would give back % taka in cash, more than its % taka', NEW.payment_id, v_back, p.amount_taka
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NULL;
        END;
        $$;
        DROP TRIGGER refunds_money_guard ON refunds;
        CREATE TRIGGER refunds_money_guard
            AFTER INSERT OR UPDATE OF status, amount_taka, cash_taka, wallet_taka, from_payment_taka, checkout_id, payment_id ON refunds
            FOR EACH ROW EXECUTE FUNCTION refunds_money_guard();

        CREATE TABLE refund_requests (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            checkout_id uuid NOT NULL,
            asked_by uuid NOT NULL,
            for_user_id uuid NOT NULL,
            reason text NOT NULL,
            status text NOT NULL DEFAULT 'open',
            refund_id uuid NULL,
            answer text NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT refund_requests_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE RESTRICT,
            CONSTRAINT refund_requests_asked_by_foreign FOREIGN KEY (asked_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT refund_requests_for_user_id_foreign FOREIGN KEY (for_user_id) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT refund_requests_refund_checkout_foreign FOREIGN KEY (refund_id, checkout_id) REFERENCES refunds (id, checkout_id) ON DELETE RESTRICT,
            CONSTRAINT refund_requests_status_check CHECK (status IN ('open','answered')),
            CONSTRAINT refund_requests_reason_check CHECK (char_length(btrim(reason)) BETWEEN 1 AND 500),
            CONSTRAINT refund_requests_answer_check CHECK (
                (status = 'open' AND refund_id IS NULL AND answer IS NULL)
                OR (status = 'answered' AND (refund_id IS NOT NULL OR coalesce(char_length(btrim(answer)), 0) > 0)))
        );
        CREATE UNIQUE INDEX refund_requests_one_open_unique ON refund_requests (checkout_id) WHERE status = 'open';
        CREATE INDEX refund_requests_open_index ON refund_requests (created_at) WHERE status = 'open';
        CREATE INDEX refund_requests_checkout_id_index ON refund_requests (checkout_id, created_at DESC);
        CREATE INDEX refund_requests_asked_by_index ON refund_requests (asked_by);
        CREATE INDEX refund_requests_for_user_id_index ON refund_requests (for_user_id);
        CREATE INDEX refund_requests_refund_index ON refund_requests (refund_id, checkout_id) WHERE refund_id IS NOT NULL;
        SQL;

    private const string DUES_AND_BASKETS = <<<'SQL'
        ALTER TABLE patient_dues
            ADD COLUMN in_checkout_id uuid NULL,
            ADD COLUMN netted_taka bigint NOT NULL DEFAULT 0,
            ADD COLUMN owed_taka bigint GENERATED ALWAYS AS (amount_taka - netted_taka) STORED,
            DROP CONSTRAINT patient_dues_status_check,
            ADD CONSTRAINT patient_dues_status_check CHECK (status IN ('open','paid','waived','netted')),
            ADD CONSTRAINT patient_dues_netted_check CHECK (netted_taka >= 0 AND netted_taka <= amount_taka
                AND (status = 'netted') = (netted_taka = amount_taka)),
            ADD CONSTRAINT patient_dues_owed_check CHECK (owed_taka >= 0),
            ADD CONSTRAINT patient_dues_in_checkout_foreign FOREIGN KEY (in_checkout_id, person_id)
                REFERENCES checkouts (id, person_id) ON DELETE RESTRICT;
        CREATE INDEX patient_dues_in_checkout_index ON patient_dues (in_checkout_id, person_id) WHERE in_checkout_id IS NOT NULL;

        -- Which due a line asks for. A basket that was let go no longer holds its dues (in_checkout_id), and a late payment must still
        -- find the very dues it was for.
        ALTER TABLE checkout_lines
            ADD COLUMN patient_due_id uuid NULL,
            ADD CONSTRAINT checkout_lines_patient_due_id_foreign FOREIGN KEY (patient_due_id) REFERENCES patient_dues (id) ON DELETE RESTRICT,
            ADD CONSTRAINT checkout_lines_due_check CHECK (patient_due_id IS NULL OR kind = 'due');
        CREATE INDEX checkout_lines_patient_due_id_index ON checkout_lines (patient_due_id) WHERE patient_due_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION patient_dues_netted_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF NEW.netted_taka < OLD.netted_taka
               OR (NEW.netted_taka > OLD.netted_taka AND (OLD.status <> 'open' OR OLD.in_checkout_id IS NOT NULL)) THEN
                RAISE EXCEPTION 'due %: the netted part only grows, only while the due is open and in no basket', OLD.id
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER patient_dues_netted_guard BEFORE UPDATE OF netted_taka ON patient_dues
            FOR EACH ROW EXECUTE FUNCTION patient_dues_netted_guard();

        CREATE OR REPLACE FUNCTION patient_dues_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'UPDATE' THEN
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'open' AND NEW.status IN ('paid','waived','netted')) THEN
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

        CREATE OR REPLACE FUNCTION checkouts_assert_dues_paid(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_dues_added bigint;
            v_dues_paid bigint;
        BEGIN
            SELECT dues_added_taka INTO v_dues_added FROM checkouts WHERE id = p_checkout;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            SELECT coalesce(sum(owed_taka), 0) INTO v_dues_paid FROM patient_dues
                WHERE paid_checkout_id = p_checkout AND status = 'paid';
            IF v_dues_paid <> v_dues_added THEN
                RAISE EXCEPTION 'checkout % added % taka of dues but the dues it paid sum to % taka', p_checkout, v_dues_added, v_dues_paid
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        -- The next booking pays every open due of the person (CR-08), so none may be outside THIS basket: neither free nor in another
        -- one that is not paid. Else a payment that is begun and left would let the due slip past every booking after it (N11).
        CREATE OR REPLACE FUNCTION checkouts_assert_no_due_left_out(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_due record;
        BEGIN
            SELECT d.id, d.in_checkout_id INTO v_due FROM checkouts c
                JOIN patient_dues d ON d.person_id = c.person_id AND d.status = 'open' AND d.in_checkout_id IS DISTINCT FROM c.id
                WHERE c.id = p_checkout AND c.purpose_type = 'booking' ORDER BY d.id LIMIT 1;
            IF FOUND THEN
                RAISE EXCEPTION 'booking checkout % leaves out the open due %, which is in %', p_checkout, v_due.id,
                    coalesce('basket ' || v_due.in_checkout_id, 'no basket') USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;
        CREATE OR REPLACE FUNCTION payments_open_dues_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            PERFORM checkouts_assert_no_due_left_out(NEW.checkout_id);
            RETURN NULL;
        END;
        $$;
        CREATE CONSTRAINT TRIGGER payments_open_dues_check AFTER INSERT ON payments
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW
            -- Only an attempt asks. Money that is there already (a second payment under one number, held or on its way back) is recorded.
            WHEN (NOT NEW.late_after_hold AND NEW.status <> 'on_hold')
            EXECUTE FUNCTION payments_open_dues_check();

        CREATE OR REPLACE FUNCTION checkouts_settle_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_paid bigint;
        BEGIN
            -- Runs at commit: read the row as it is now.
            SELECT id, total_taka, status INTO c FROM checkouts WHERE id = NEW.id;
            IF NOT FOUND OR c.status NOT IN ('paid','free','partially_refunded','refunded') THEN
                RETURN NULL;
            END IF;
            -- Payments of the paid family count, so a refund in the same transaction cannot hide the sum.
            -- A payment that came after the hold expired (RT-09) is refunded in full and never pays the basket.
            SELECT coalesce(sum(amount_taka), 0) INTO v_paid FROM payments
                WHERE checkout_id = c.id AND status IN ('paid','partially_refunded','refunded') AND NOT late_after_hold;
            IF v_paid <> c.total_taka THEN
                RAISE EXCEPTION 'checkout % is % but its gateway payments sum to % taka, not the total % taka', c.id, c.status, v_paid, c.total_taka
                    USING ERRCODE = 'check_violation';
            END IF;
            PERFORM checkouts_assert_dues_paid(c.id);
            -- G2: a due that arose while the bank had the money is asked for the next time. Without the bank it is asked here.
            IF c.total_taka = 0 THEN
                PERFORM checkouts_assert_no_due_left_out(c.id);
            END IF;
            RETURN NULL;
        END;
        $$;

        -- M4: as "free" the wallet money of a basket could never go back.
        ALTER TABLE checkouts ADD CONSTRAINT checkouts_free_no_wallet_check CHECK (status <> 'free' OR wallet_used_taka = 0);
        DO $$
        DECLARE v_ids text;
        BEGIN
            SELECT string_agg(purpose_id::text, ', ') INTO v_ids FROM (SELECT purpose_id FROM checkouts
                WHERE purpose_type = 'booking' AND status IN ('open','awaiting_payment','paid','free','partially_refunded')
                GROUP BY purpose_id HAVING count(*) > 1) x;
            IF v_ids IS NOT NULL THEN
                RAISE EXCEPTION 'bookings with two living baskets: %', v_ids USING ERRCODE = 'check_violation';
            END IF;
        END $$;
        CREATE UNIQUE INDEX checkouts_one_living_basket_unique ON checkouts (purpose_id)
            WHERE purpose_type = 'booking' AND status IN ('open','awaiting_payment','paid','free','partially_refunded');
        -- Q: my payments, newest first, with a cursor (also serves the payer foreign key).
        DROP INDEX checkouts_payer_user_id_index;
        CREATE INDEX checkouts_payer_created_index ON checkouts (payer_user_id, created_at DESC, id DESC);
        -- Q: baskets past their end.
        CREATE INDEX checkouts_expires_at_index ON checkouts (expires_at) WHERE status IN ('open','awaiting_payment');

        ALTER TABLE bookings DROP CONSTRAINT bookings_refund_reason_check,
            ADD CONSTRAINT bookings_refund_reason_check CHECK (refund_reason IN ('patient_cancel','doctor_unavailable',
                'office_cancel','instant_queue_timeout','queue_left','hold_expired_paid','doctor_no_show','patient_no_show',
                'call_not_enough','consent_refused','call_not_started'));
        SQL;

    private const string PAPERS = <<<'SQL'
        ALTER TABLE invoices DROP CONSTRAINT invoices_number_series_check,
            ADD CONSTRAINT invoices_number_series_check CHECK (number ~ '^[A-Z]{2,6}-[0-9]{4}-[0-9]{6,}$');
        -- A basket paid by the wallet alone has one receipt too.
        CREATE UNIQUE INDEX invoices_receipt_without_payment_unique ON invoices (checkout_id) WHERE kind = 'receipt' AND payment_id IS NULL;
        -- Q: papers without a PDF.
        CREATE INDEX invoices_without_pdf_index ON invoices (issued_at) WHERE pdf_file_id IS NULL;

        CREATE OR REPLACE FUNCTION invoices_frozen_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF to_jsonb(NEW) - ARRAY['updated_at','pdf_file_id'] IS DISTINCT FROM to_jsonb(OLD) - ARRAY['updated_at','pdf_file_id']
               OR (OLD.pdf_file_id IS NOT NULL AND NEW.pdf_file_id IS DISTINCT FROM OLD.pdf_file_id) THEN
                RAISE EXCEPTION 'paper % is issued: it never changes, only its PDF is filled in once', OLD.number
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER invoices_frozen_guard BEFORE UPDATE ON invoices
            FOR EACH ROW EXECUTE FUNCTION invoices_frozen_guard();

        -- The lines come with the paper, in one transaction; its created_at says which one, so the database writes it (N12).
        CREATE OR REPLACE FUNCTION invoices_stamp_created_at() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            NEW.created_at := now();
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER invoices_stamp_created_at BEFORE INSERT ON invoices
            FOR EACH ROW EXECUTE FUNCTION invoices_stamp_created_at();

        CREATE OR REPLACE FUNCTION invoice_lines_frozen_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_paper record;
        BEGIN
            SELECT number, pdf_file_id, created_at INTO v_paper FROM invoices WHERE id = CASE WHEN TG_OP = 'INSERT' THEN NEW.invoice_id ELSE OLD.invoice_id END;
            IF NOT FOUND THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END; -- the paper itself goes (CASCADE), or the foreign key speaks
            END IF;
            IF TG_OP <> 'INSERT' OR v_paper.pdf_file_id IS NOT NULL OR v_paper.created_at IS DISTINCT FROM now() THEN
                RAISE EXCEPTION 'paper % is issued: its lines never change', v_paper.number USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER invoice_lines_frozen_guard BEFORE INSERT OR UPDATE OR DELETE ON invoice_lines
            FOR EACH ROW EXECUTE FUNCTION invoice_lines_frozen_guard();
        SQL;

    private const string TWO_PEOPLE = <<<'SQL'
        CREATE TABLE money_approvals (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            kind text NOT NULL,
            subject_id uuid NOT NULL,
            amount_taka bigint NOT NULL,
            beneficiary_user_id uuid NULL,
            reason text NOT NULL,
            payload jsonb NULL,
            payload_hash bytea NOT NULL,
            requested_by uuid NOT NULL,
            status text NOT NULL DEFAULT 'pending',
            expires_at timestamptz(6) NOT NULL,
            decided_by uuid NULL,
            decided_at timestamptz(6) NULL,
            created_at timestamptz(6) NOT NULL DEFAULT now(),
            updated_at timestamptz(6) NOT NULL DEFAULT now(),
            CONSTRAINT money_approvals_beneficiary_user_id_foreign FOREIGN KEY (beneficiary_user_id) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT money_approvals_requested_by_foreign FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT money_approvals_decided_by_foreign FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE RESTRICT,
            CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout','held_payment',
                'bank_panel','item_failed','payout_hold_lift','setting_value')),
            CONSTRAINT money_approvals_amount_check CHECK (amount_taka >= 0),
            CONSTRAINT money_approvals_reason_check CHECK (char_length(btrim(reason)) BETWEEN 10 AND 500),
            CONSTRAINT money_approvals_payload_check CHECK (kind <> 'setting_value'
                OR (payload IS NOT NULL AND jsonb_typeof(payload) = 'object' AND payload ?& ARRAY['key','value'])),
            CONSTRAINT money_approvals_payload_hash_check CHECK (octet_length(payload_hash) = 32),
            CONSTRAINT money_approvals_status_check CHECK (status IN ('pending','approved','refused','expired','cancelled')),
            CONSTRAINT money_approvals_expires_check CHECK (expires_at > created_at),
            CONSTRAINT money_approvals_decision_check CHECK (
                (status IN ('pending','expired') AND decided_by IS NULL AND (status = 'expired') = (decided_at IS NOT NULL))
                OR (status = 'cancelled' AND decided_by IS NOT NULL AND decided_by = requested_by AND decided_at IS NOT NULL)
                OR (status IN ('approved','refused') AND decided_by IS NOT NULL AND decided_at IS NOT NULL AND decided_by <> requested_by)),
            CONSTRAINT money_approvals_not_for_oneself_check CHECK (beneficiary_user_id IS NULL
                OR (beneficiary_user_id <> requested_by AND (decided_by IS NULL OR beneficiary_user_id <> decided_by)))
        );
        CREATE UNIQUE INDEX money_approvals_one_pending_unique ON money_approvals (kind, subject_id) WHERE status = 'pending';
        CREATE INDEX money_approvals_pending_index ON money_approvals (created_at DESC) WHERE status = 'pending';
        CREATE INDEX money_approvals_subject_index ON money_approvals (kind, subject_id, created_at DESC);
        CREATE INDEX money_approvals_requested_by_index ON money_approvals (requested_by);
        CREATE INDEX money_approvals_decided_by_index ON money_approvals (decided_by) WHERE decided_by IS NOT NULL;
        CREATE INDEX money_approvals_beneficiary_user_id_index ON money_approvals (beneficiary_user_id) WHERE beneficiary_user_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION money_approvals_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP IN ('DELETE','TRUNCATE') THEN
                RAISE EXCEPTION 'money_approvals: a request is never deleted' USING ERRCODE = 'check_violation';
            END IF;
            IF TG_OP = 'INSERT' AND NEW.status <> 'pending' THEN
                RAISE EXCEPTION 'a money approval is asked for first (pending), not %', NEW.status USING ERRCODE = 'check_violation';
            END IF;
            IF TG_OP = 'UPDATE' THEN
                IF OLD.status <> 'pending' THEN
                    RAISE EXCEPTION 'money approval % is % and never changes again', OLD.id, OLD.status USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.kind, NEW.subject_id, NEW.amount_taka, NEW.beneficiary_user_id, NEW.reason, NEW.payload, NEW.payload_hash,
                    NEW.requested_by, NEW.expires_at, NEW.created_at)
                   IS DISTINCT FROM (OLD.kind, OLD.subject_id, OLD.amount_taka, OLD.beneficiary_user_id, OLD.reason, OLD.payload,
                    OLD.payload_hash, OLD.requested_by, OLD.expires_at, OLD.created_at) THEN
                    RAISE EXCEPTION 'money approval %: what was asked for is set once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status <> 'pending' THEN
                    NEW.decided_at := now(); -- always the transaction time: setting_changes_second_person compares it
                END IF;
            END IF;
            -- One person may have a staff login and a patient login on one phone.
            IF users_same_person(NEW.beneficiary_user_id, NEW.requested_by) OR users_same_person(NEW.beneficiary_user_id, NEW.decided_by)
               OR (NEW.status IN ('approved','refused') AND users_same_person(NEW.requested_by, NEW.decided_by)) THEN
                RAISE EXCEPTION 'money approval %: asker, approver and the one who gets the money are three people', NEW.id
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER money_approvals_guard BEFORE INSERT OR UPDATE OR DELETE ON money_approvals
            FOR EACH ROW EXECUTE FUNCTION money_approvals_guard();
        CREATE TRIGGER money_approvals_no_truncate BEFORE TRUNCATE ON money_approvals
            FOR EACH STATEMENT EXECUTE FUNCTION money_approvals_guard();

        -- Decision 47: the limit of the second person needs a second person itself. WP-14 adds its keys to this list.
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
        CREATE TRIGGER setting_changes_second_person BEFORE INSERT ON setting_changes
            FOR EACH ROW EXECUTE FUNCTION setting_changes_second_person();
        SQL;

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::TAKE_AWAY);
        DB::unprepared(self::BUILT_BEFORE);
    }

    private const string TAKE_AWAY = <<<'SQL'
        SELECT payments_assert_can_go_back();

        DROP TRIGGER setting_changes_second_person ON setting_changes;
        DROP FUNCTION setting_changes_second_person();
        DROP TABLE money_approvals;
        DROP FUNCTION money_approvals_guard();

        DROP TRIGGER invoice_lines_frozen_guard ON invoice_lines;
        DROP TRIGGER invoices_frozen_guard ON invoices;
        DROP TRIGGER invoices_stamp_created_at ON invoices;
        DROP FUNCTION invoice_lines_frozen_guard(), invoices_frozen_guard(), invoices_stamp_created_at();
        DROP INDEX invoices_receipt_without_payment_unique, invoices_without_pdf_index;
        ALTER TABLE invoices DROP CONSTRAINT invoices_number_series_check,
            ADD CONSTRAINT invoices_number_series_check CHECK (
                (kind = 'receipt' AND number LIKE 'RCT-%') OR (kind = 'invoice' AND number LIKE 'INV-%')
                OR (kind = 'credit_note' AND number LIKE 'CRN-%'));

        ALTER TABLE bookings DROP CONSTRAINT bookings_refund_reason_check,
            ADD CONSTRAINT bookings_refund_reason_check CHECK (refund_reason IN ('patient_cancel','doctor_unavailable',
                'office_cancel','instant_queue_timeout','queue_left','hold_expired_paid','doctor_no_show','patient_no_show'));

        ALTER TABLE checkouts DROP CONSTRAINT checkouts_free_no_wallet_check;
        DROP INDEX checkouts_one_living_basket_unique, checkouts_payer_created_index, checkouts_expires_at_index;
        CREATE INDEX checkouts_payer_user_id_index ON checkouts (payer_user_id);
        DROP TRIGGER payments_open_dues_check ON payments;
        DROP FUNCTION payments_open_dues_check();

        ALTER TABLE checkout_lines DROP COLUMN patient_due_id;
        DROP TRIGGER patient_dues_netted_guard ON patient_dues;
        DROP FUNCTION patient_dues_netted_guard();
        ALTER TABLE patient_dues DROP CONSTRAINT patient_dues_owed_check, DROP CONSTRAINT patient_dues_netted_check,
            DROP CONSTRAINT patient_dues_status_check, DROP CONSTRAINT patient_dues_in_checkout_foreign;
        ALTER TABLE patient_dues DROP COLUMN owed_taka, DROP COLUMN netted_taka, DROP COLUMN in_checkout_id,
            ADD CONSTRAINT patient_dues_status_check CHECK (status IN ('open','paid','waived'));

        DROP TABLE refund_requests;
        DROP TRIGGER refunds_new_columns_guard ON refunds;
        DROP TRIGGER refunds_two_people ON refunds;
        DROP TRIGGER refunds_money_guard ON refunds;
        DROP FUNCTION refunds_new_columns_guard(), refunds_two_people(), users_same_person(uuid, uuid);
        DROP INDEX refunds_one_live_per_cause_unique;
        CREATE UNIQUE INDEX refunds_one_live_per_cause_unique ON refunds (reason_code, cause_ref)
            WHERE status NOT IN ('failed','rejected') AND reason_code NOT IN ('complaint','admin');
        ALTER TABLE refunds DROP CONSTRAINT refunds_reason_code_check, DROP CONSTRAINT refunds_from_payment_check,
            DROP CONSTRAINT refunds_to_send_check, DROP CONSTRAINT refunds_gateway_no_check;
        ALTER TABLE refunds DROP COLUMN gateway_refund_no, DROP COLUMN retry_of_id, DROP COLUMN debt_entry_id, DROP COLUMN booking_id,
            DROP COLUMN from_payment_taka, DROP COLUMN base_taka, DROP COLUMN to_send_taka, DROP COLUMN second_person_needed,
            DROP COLUMN next_check_at, DROP COLUMN checks,
            ADD CONSTRAINT refunds_reason_code_check CHECK (reason_code IN ('doctor_no_show','patient_cancel','reschedule_rule',
                'call_not_enough','fee_difference','instant_queue_timeout','hold_expired_paid','consent_refused',
                'unable_to_complete','complaint','admin'));
        CREATE TRIGGER refunds_money_guard
            AFTER INSERT OR UPDATE OF status, amount_taka, cash_taka, wallet_taka, checkout_id, payment_id ON refunds
            FOR EACH ROW EXECUTE FUNCTION refunds_money_guard();
        SQL;

    /** The bodies of 000900 and 000910, word for word (Wp13SchemaTest compares them). */
    private const string BUILT_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION checkouts_assert_dues_paid(p_checkout uuid) RETURNS void
        LANGUAGE plpgsql AS $$
        DECLARE
            v_dues_added bigint;
            v_dues_paid bigint;
        BEGIN
            SELECT dues_added_taka INTO v_dues_added FROM checkouts WHERE id = p_checkout;
            IF NOT FOUND THEN
                RETURN;
            END IF;
            -- patient_dues and payments are created by migration 000910; PL/pgSQL resolves them when it runs.
            SELECT coalesce(sum(amount_taka), 0) INTO v_dues_paid FROM patient_dues
                WHERE paid_checkout_id = p_checkout AND status = 'paid';
            IF v_dues_paid <> v_dues_added THEN
                RAISE EXCEPTION 'checkout % added % taka of dues but the dues it paid sum to % taka', p_checkout, v_dues_added, v_dues_paid
                    USING ERRCODE = 'check_violation';
            END IF;
        END;
        $$;

        CREATE OR REPLACE FUNCTION checkouts_settle_check() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            c record;
            v_paid bigint;
            v_open_due uuid;
        BEGIN
            -- Runs at commit: read the row as it is now.
            SELECT id, person_id, purpose_type, total_taka, status INTO c FROM checkouts WHERE id = NEW.id;
            IF NOT FOUND OR c.status NOT IN ('paid','free','partially_refunded','refunded') THEN
                RETURN NULL;
            END IF;
            -- Payments of the paid family count, so a refund in the same transaction cannot hide the sum.
            -- A payment that came after the hold expired (RT-09) is refunded in full and never pays the basket.
            SELECT coalesce(sum(amount_taka), 0) INTO v_paid FROM payments
                WHERE checkout_id = c.id AND status IN ('paid','partially_refunded','refunded') AND NOT late_after_hold;
            IF v_paid <> c.total_taka THEN
                RAISE EXCEPTION 'checkout % is % but its gateway payments sum to % taka, not the total % taka', c.id, c.status, v_paid, c.total_taka
                    USING ERRCODE = 'check_violation';
            END IF;
            PERFORM checkouts_assert_dues_paid(c.id);
            IF c.purpose_type = 'booking' THEN
                SELECT id INTO v_open_due FROM patient_dues WHERE person_id = c.person_id AND status = 'open' LIMIT 1;
                IF v_open_due IS NOT NULL THEN
                    RAISE EXCEPTION 'booking checkout % cannot be % while due % of the person is still open', c.id, c.status, v_open_due
                        USING ERRCODE = 'check_violation';
                END IF;
            END IF;
            RETURN NULL;
        END;
        $$;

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
        DROP FUNCTION checkouts_assert_no_due_left_out(uuid);
        SQL;
};
