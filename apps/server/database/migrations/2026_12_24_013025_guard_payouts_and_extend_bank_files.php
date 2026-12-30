<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The money of the doctors and the file of the bank (plan-WP-13, 013025; decisions 37, 40, 41, 43).
 *
 * - Payouts: nobody decides, makes, approves or marks where their own money sits, compared by login and by phone number. Only a draft is
 *   cancelled as a whole. An item that has ended has its entry in the books, a paid one its reference, and who said so (`marked_by`).
 * - `doctor_earnings`: the index of the shares that still have something left and no day of release yet; and `needs_decision_at` for what a refund
 *   rule left to a doctor who did not come: nobody has earned it, so two people say who gets it (`money_approvals.kind` = left_share).
 * - `settlement_imports`: the same file only once (`file_sha256`), what the bank paid (`net_paisa`), one entry a file (P17), and which column
 *   of the file meant what (`column_map`): the payment company may change its file, so the next one begins with the map of the last.
 * - `settlement_rows`: in paisa as the bank writes them; the whole taka of before are filled from them and only read. A refund stands below
 *   zero and names the refund, or the wallet money that went to a card.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            CREATE INDEX doctor_earnings_no_day_index ON doctor_earnings (id)
                WHERE kind = 'consult' AND released_at IS NULL AND release_at IS NULL AND share_taka > clawed_back_taka;
            ALTER TABLE doctor_earnings
                ADD COLUMN needs_decision_at timestamptz(6) NULL,
                ADD CONSTRAINT doctor_earnings_needs_decision_check CHECK (needs_decision_at IS NULL OR kind = 'consult');
            CREATE INDEX doctor_earnings_needs_decision_index ON doctor_earnings (needs_decision_at, id)
                WHERE needs_decision_at IS NOT NULL AND released_at IS NULL AND release_at IS NULL AND share_taka > clawed_back_taka;
            ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check;
            ALTER TABLE money_approvals ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout',
                'held_payment','bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value'));
            -- The new account of a doctor who has left stands here only while the question waits: with the answer it goes to the doctor or away.
            ALTER TABLE money_approvals ADD COLUMN account_enc text NULL,
                ADD CONSTRAINT money_approvals_account_check CHECK ((account_enc IS NOT NULL) = (kind = 'left_account' AND status = 'pending'));
            CREATE OR REPLACE FUNCTION money_approvals_account_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.account_enc IS NOT NULL AND NEW.account_enc IS DISTINCT FROM OLD.account_enc THEN
                    RAISE EXCEPTION 'money approval %: the account that was asked for is set once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER money_approvals_account_guard BEFORE UPDATE OF account_enc ON money_approvals
                FOR EACH ROW EXECUTE FUNCTION money_approvals_account_guard();
            -- What does not agree any more, the last answer first. What is open has its own index (013015).
            CREATE INDEX money_differences_closed_index ON money_differences (solved_at DESC, id DESC) WHERE status <> 'open';
            -- The page of one account of the books, the newest line first.
            CREATE INDEX journal_lines_account_newest_index ON journal_lines (account_id, occurred_at DESC, id DESC);
            -- The bank names money that went back by its own number, in the file as in the panel.
            CREATE INDEX refunds_gateway_refund_ref_index ON refunds (gateway_refund_ref) WHERE gateway_refund_ref IS NOT NULL;
            CREATE INDEX wallet_payouts_gateway_refund_ref_index ON wallet_payouts (gateway_refund_ref) WHERE gateway_refund_ref IS NOT NULL;

            ALTER TABLE payout_items
                ADD COLUMN marked_by uuid NULL,
                ADD COLUMN marked_at timestamptz(6) NULL,
                ADD CONSTRAINT payout_items_marked_by_foreign FOREIGN KEY (marked_by) REFERENCES users (id) ON DELETE RESTRICT,
                ADD CONSTRAINT payout_items_marked_check CHECK ((marked_by IS NULL) = (marked_at IS NULL) AND (marked_by IS NULL OR status <> 'pending')),
                ADD CONSTRAINT payout_items_ended_check CHECK (status = 'pending' OR journal_entry_id IS NOT NULL),
                ADD CONSTRAINT payout_items_reference_check CHECK (status <> 'paid' OR coalesce(char_length(btrim(reference)), 0) > 0);
            CREATE INDEX payout_items_marked_by_index ON payout_items (marked_by) WHERE marked_by IS NOT NULL;
            -- The account a payout went to goes some time after its end; its last four digits stay.
            CREATE INDEX payout_items_account_to_wipe_index ON payout_items (marked_at) WHERE account_enc IS NOT NULL AND marked_at IS NOT NULL;

            CREATE OR REPLACE FUNCTION withdrawal_requests_people_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.decided_by IS NOT NULL AND users_same_person(NEW.decided_by, (SELECT user_id FROM doctors WHERE id = NEW.doctor_id)) THEN
                    RAISE EXCEPTION 'withdrawal request %: nobody decides about their own money', NEW.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER withdrawal_requests_people_guard BEFORE INSERT OR UPDATE OF decided_by, doctor_id ON withdrawal_requests
                FOR EACH ROW EXECUTE FUNCTION withdrawal_requests_people_guard();

            -- It runs after payout_items_guard, which has written the row of the run: an approval at the same moment waits for this item.
            CREATE OR REPLACE FUNCTION payout_items_people_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_doctor uuid;
                v_run payout_runs%ROWTYPE;
            BEGIN
                SELECT user_id INTO v_doctor FROM doctors WHERE id = NEW.doctor_id;
                SELECT * INTO v_run FROM payout_runs WHERE id = NEW.payout_run_id;
                IF users_same_person(v_doctor, v_run.created_by) OR users_same_person(v_doctor, v_run.approved_by) OR users_same_person(v_doctor, NEW.marked_by) THEN
                    RAISE EXCEPTION 'payout item %: nobody makes, approves or marks a batch in which their own money sits', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'UPDATE' AND OLD.marked_by IS NOT NULL AND (NEW.marked_by, NEW.marked_at) IS DISTINCT FROM (OLD.marked_by, OLD.marked_at) THEN
                    RAISE EXCEPTION 'payout item %: who marked it never changes', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_items_people_guard BEFORE INSERT OR UPDATE OF marked_by, marked_at ON payout_items
                FOR EACH ROW EXECUTE FUNCTION payout_items_people_guard();

            CREATE OR REPLACE FUNCTION payout_runs_people_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND OLD.status = 'approved' AND NEW.status = 'cancelled' THEN
                    RAISE EXCEPTION 'payout run % is approved: money may be on its way, so its items are marked one by one', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.approved_by IS NULL OR (TG_OP = 'UPDATE' AND NEW.approved_by IS NOT DISTINCT FROM OLD.approved_by) THEN
                    RETURN NEW;
                END IF;
                -- The same login is refused by payout_runs_two_people_check; here it is the same human with another login.
                IF NEW.approved_by <> NEW.created_by AND users_same_person(NEW.approved_by, NEW.created_by) THEN
                    RAISE EXCEPTION 'payout run %: whoever made it does not approve it', NEW.id USING ERRCODE = 'check_violation';
                END IF;
                IF EXISTS (SELECT 1 FROM payout_items i JOIN doctors d ON d.id = i.doctor_id
                    WHERE i.payout_run_id = NEW.id AND users_same_person(d.user_id, NEW.approved_by)) THEN
                    RAISE EXCEPTION 'payout run %: nobody makes, approves or marks a batch in which their own money sits', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_runs_people_guard BEFORE INSERT OR UPDATE OF status, approved_by ON payout_runs
                FOR EACH ROW EXECUTE FUNCTION payout_runs_people_guard();

            ALTER TABLE settlement_imports
                ADD COLUMN column_map jsonb NULL,
                ADD COLUMN file_sha256 bytea NULL,
                ADD COLUMN net_paisa bigint NULL,
                ADD COLUMN journal_entry_id uuid NULL,
                ADD CONSTRAINT settlement_imports_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                ADD CONSTRAINT settlement_imports_file_sha256_unique UNIQUE (file_sha256),
                ADD CONSTRAINT settlement_imports_journal_entry_id_unique UNIQUE (journal_entry_id),
                ADD CONSTRAINT settlement_imports_file_sha256_check CHECK (file_sha256 IS NULL OR octet_length(file_sha256) = 32),
                ADD CONSTRAINT settlement_imports_column_map_check CHECK (column_map IS NULL OR jsonb_typeof(column_map) = 'object');
            -- The practice bank has files too, as it has payments (013005).
            ALTER TABLE settlement_imports DROP CONSTRAINT settlement_imports_gateway_check;
            ALTER TABLE settlement_imports ADD CONSTRAINT settlement_imports_gateway_check CHECK (gateway IN ('sslcommerz','practice'));
            -- The files, newest first.
            CREATE INDEX settlement_imports_created_index ON settlement_imports (created_at DESC, id DESC);

            CREATE OR REPLACE FUNCTION settlement_imports_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND OLD.gateway = 'practice' THEN
                    RETURN OLD;
                END IF;
                IF OLD.journal_entry_id IS NOT NULL AND (TG_OP = 'DELETE' OR (NEW.journal_entry_id, NEW.net_paisa, NEW.file_sha256, NEW.file_id, NEW.gateway)
                    IS DISTINCT FROM (OLD.journal_entry_id, OLD.net_paisa, OLD.file_sha256, OLD.file_id, OLD.gateway)) THEN
                    RAISE EXCEPTION 'bank file % is in the books: it stays as it is', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END;
            $$;
            CREATE TRIGGER settlement_imports_guard BEFORE UPDATE OR DELETE ON settlement_imports
                FOR EACH ROW EXECUTE FUNCTION settlement_imports_guard();

            ALTER TABLE settlement_rows
                ADD COLUMN kind text NULL,
                ADD COLUMN amount_paisa bigint NULL,
                ADD COLUMN fee_paisa bigint NULL,
                ADD COLUMN refund_id uuid NULL,
                ADD COLUMN wallet_payout_id uuid NULL,
                ADD COLUMN repeat_no integer NOT NULL DEFAULT 1;
            UPDATE settlement_rows SET amount_paisa = amount_taka * 100, fee_paisa = fee_taka * 100, kind = CASE WHEN amount_taka < 0 THEN 'refund' ELSE 'payment' END;
            UPDATE settlement_rows s SET repeat_no = n.no FROM (SELECT id, row_number() OVER (PARTITION BY tran_id, kind, amount_paisa, fee_paisa, settled_on ORDER BY id) AS no FROM settlement_rows) n
                WHERE n.id = s.id AND n.no > 1;
            SET CONSTRAINTS ALL IMMEDIATE;
            ALTER TABLE settlement_rows
                ALTER COLUMN kind SET NOT NULL,
                ALTER COLUMN amount_paisa SET NOT NULL,
                ALTER COLUMN fee_paisa SET NOT NULL,
                ADD CONSTRAINT settlement_rows_refund_id_foreign FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT,
                ADD CONSTRAINT settlement_rows_wallet_payout_id_foreign FOREIGN KEY (wallet_payout_id) REFERENCES wallet_payouts (id) ON DELETE RESTRICT,
                ADD CONSTRAINT settlement_rows_kind_check CHECK (kind IN ('payment','refund')),
                ADD CONSTRAINT settlement_rows_paisa_amount_check CHECK (kind = 'payment' OR amount_paisa <= 0),
                ADD CONSTRAINT settlement_rows_paisa_fee_check CHECK (fee_paisa >= 0),
                ADD CONSTRAINT settlement_rows_repeat_no_check CHECK (repeat_no >= 1),
                ADD CONSTRAINT settlement_rows_subject_check CHECK (num_nonnulls(refund_id, wallet_payout_id) <= 1 AND (kind = 'refund' OR num_nonnulls(refund_id, wallet_payout_id) = 0)),
                DROP CONSTRAINT settlement_rows_matched_payment_check,
                ADD CONSTRAINT settlement_rows_matched_payment_check CHECK (match_status <> 'matched' OR (kind = 'payment' AND payment_id IS NOT NULL)
                    OR (kind = 'refund' AND num_nonnulls(refund_id, wallet_payout_id) = 1));
            DROP INDEX settlement_rows_matched_payment_unique;
            CREATE UNIQUE INDEX settlement_rows_matched_payment_unique ON settlement_rows (payment_id) WHERE match_status = 'matched' AND kind = 'payment';
            CREATE UNIQUE INDEX settlement_rows_matched_refund_unique ON settlement_rows (refund_id) WHERE match_status = 'matched' AND refund_id IS NOT NULL;
            CREATE UNIQUE INDEX settlement_rows_matched_wallet_payout_unique ON settlement_rows (wallet_payout_id) WHERE match_status = 'matched' AND wallet_payout_id IS NOT NULL;
            -- The same money is booked once, in whatever file it comes: `repeat_no` counts equal lines inside one file, and a second file starts at 1 again.
            CREATE UNIQUE INDEX settlement_rows_once_unique ON settlement_rows (tran_id, kind, amount_paisa, fee_paisa, settled_on, repeat_no) NULLS NOT DISTINCT;
            CREATE INDEX settlement_rows_refund_id_index ON settlement_rows (refund_id) WHERE refund_id IS NOT NULL;
            CREATE INDEX settlement_rows_wallet_payout_id_index ON settlement_rows (wallet_payout_id) WHERE wallet_payout_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION settlement_rows_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    IF (NEW.import_id, NEW.tran_id, NEW.kind, NEW.amount_paisa, NEW.fee_paisa, NEW.amount_taka, NEW.fee_taka, NEW.settled_on, NEW.repeat_no)
                       IS DISTINCT FROM (OLD.import_id, OLD.tran_id, OLD.kind, OLD.amount_paisa, OLD.fee_paisa, OLD.amount_taka, OLD.fee_taka, OLD.settled_on, OLD.repeat_no) THEN
                        RAISE EXCEPTION 'settlement row %: what the bank wrote never changes', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- Paisa count. A row that comes with whole taka alone (the way of before) gets its paisa from them.
                NEW.amount_paisa := coalesce(NEW.amount_paisa, NEW.amount_taka * 100);
                NEW.fee_paisa := coalesce(NEW.fee_paisa, NEW.fee_taka * 100);
                NEW.amount_taka := round(NEW.amount_paisa / 100.0);
                NEW.fee_taka := round(NEW.fee_paisa / 100.0);
                NEW.kind := coalesce(NEW.kind, CASE WHEN NEW.amount_paisa < 0 THEN 'refund' ELSE 'payment' END);
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER settlement_rows_guard BEFORE INSERT OR UPDATE ON settlement_rows
                FOR EACH ROW EXECUTE FUNCTION settlement_rows_guard();

            -- The reset of the samples (the flag of 2026_12_22_011000) takes the payouts and the duty hours of a sample DOCTOR with it. A request
            -- and its item name each other, so this one link can wait for the end of the transaction; every other delete is refused as before.
            ALTER TABLE withdrawal_requests DROP CONSTRAINT withdrawal_requests_payout_item_foreign;
            ALTER TABLE withdrawal_requests ADD CONSTRAINT withdrawal_requests_payout_item_foreign FOREIGN KEY (payout_item_id, id)
                REFERENCES payout_items (id, withdrawal_request_id) DEFERRABLE INITIALLY IMMEDIATE;
            CREATE OR REPLACE FUNCTION doctors_is_sample_reset(p_doctor uuid) RETURNS boolean
            LANGUAGE sql STABLE AS $$
                SELECT coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                    AND EXISTS (SELECT 1 FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = p_doctor AND u.is_sample);
            $$;
            DROP TRIGGER payout_items_guard ON payout_items;
            CREATE TRIGGER payout_items_guard BEFORE INSERT OR UPDATE ON payout_items
                FOR EACH ROW EXECUTE FUNCTION payout_items_guard();
            CREATE TRIGGER payout_items_guard_delete BEFORE DELETE ON payout_items
                FOR EACH ROW WHEN (NOT doctors_is_sample_reset(OLD.doctor_id)) EXECUTE FUNCTION payout_items_guard();
            DROP TRIGGER doctor_earnings_guard ON doctor_earnings;
            CREATE TRIGGER doctor_earnings_guard BEFORE INSERT OR UPDATE ON doctor_earnings
                FOR EACH ROW EXECUTE FUNCTION doctor_earnings_guard();
            CREATE TRIGGER doctor_earnings_guard_delete BEFORE DELETE ON doctor_earnings
                FOR EACH ROW WHEN (NOT (OLD.kind = 'shift' AND doctors_is_sample_reset(OLD.doctor_id))) EXECUTE FUNCTION doctor_earnings_guard();
            SQL);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $words = '';
        foreach ([
            'payout items with the person who marked them' => 'SELECT count(*) FROM payout_items WHERE marked_by IS NOT NULL',
            'questions about a share that nobody earned' => "SELECT count(*) FROM money_approvals WHERE kind = 'left_share'",
            'questions about the last payout of a doctor' => "SELECT count(*) FROM money_approvals WHERE kind = 'last_payout'",
            'questions about the account of a doctor who has left' => "SELECT count(*) FROM money_approvals WHERE kind = 'left_account'",
            'files of the practice bank' => "SELECT count(*) FROM settlement_imports WHERE gateway = 'practice'",
            'bank files with their sum' => 'SELECT count(*) FROM settlement_imports WHERE num_nonnulls(file_sha256, net_paisa, journal_entry_id, column_map) > 0',
            'rows of a bank file with a refund or with paisa' => 'SELECT count(*) FROM settlement_rows WHERE num_nonnulls(refund_id, wallet_payout_id) > 0
                OR amount_paisa <> amount_taka * 100 OR fee_paisa <> fee_taka * 100',
        ] as $what => $sql) {
            $count = (int) DB::scalar($sql);
            $words .= $count > 0 ? "{$count} {$what}; " : '';
        }
        if ($words !== '') {
            throw new RuntimeException("cannot go back: {$words}");
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER settlement_rows_guard ON settlement_rows;
            DROP FUNCTION settlement_rows_guard();
            DROP INDEX settlement_rows_matched_payment_unique;
            DROP INDEX settlement_rows_once_unique;
            ALTER TABLE settlement_rows
                DROP CONSTRAINT settlement_rows_matched_payment_check,
                DROP COLUMN repeat_no, DROP COLUMN kind, DROP COLUMN amount_paisa, DROP COLUMN fee_paisa, DROP COLUMN refund_id, DROP COLUMN wallet_payout_id;
            ALTER TABLE settlement_rows
                ADD CONSTRAINT settlement_rows_matched_payment_check CHECK (match_status <> 'matched' OR payment_id IS NOT NULL);
            CREATE UNIQUE INDEX settlement_rows_matched_payment_unique ON settlement_rows (payment_id) WHERE match_status = 'matched';
            DROP TRIGGER settlement_imports_guard ON settlement_imports;
            DROP FUNCTION settlement_imports_guard();
            DROP TRIGGER doctor_earnings_guard_delete ON doctor_earnings;
            DROP TRIGGER doctor_earnings_guard ON doctor_earnings;
            CREATE TRIGGER doctor_earnings_guard BEFORE INSERT OR UPDATE OR DELETE ON doctor_earnings
                FOR EACH ROW EXECUTE FUNCTION doctor_earnings_guard();
            DROP TRIGGER payout_items_guard_delete ON payout_items;
            DROP TRIGGER payout_items_guard ON payout_items;
            CREATE TRIGGER payout_items_guard BEFORE INSERT OR UPDATE OR DELETE ON payout_items
                FOR EACH ROW EXECUTE FUNCTION payout_items_guard();
            DROP FUNCTION doctors_is_sample_reset(uuid);
            ALTER TABLE withdrawal_requests DROP CONSTRAINT withdrawal_requests_payout_item_foreign;
            ALTER TABLE withdrawal_requests ADD CONSTRAINT withdrawal_requests_payout_item_foreign FOREIGN KEY (payout_item_id, id)
                REFERENCES payout_items (id, withdrawal_request_id) ON DELETE RESTRICT;
            DROP INDEX settlement_imports_created_index;
            ALTER TABLE settlement_imports DROP CONSTRAINT settlement_imports_gateway_check;
            ALTER TABLE settlement_imports ADD CONSTRAINT settlement_imports_gateway_check CHECK (gateway IN ('sslcommerz'));
            ALTER TABLE settlement_imports DROP COLUMN column_map, DROP COLUMN file_sha256, DROP COLUMN net_paisa, DROP COLUMN journal_entry_id;
            DROP TRIGGER payout_runs_people_guard ON payout_runs;
            DROP FUNCTION payout_runs_people_guard();
            DROP TRIGGER payout_items_people_guard ON payout_items;
            DROP FUNCTION payout_items_people_guard();
            DROP TRIGGER withdrawal_requests_people_guard ON withdrawal_requests;
            DROP FUNCTION withdrawal_requests_people_guard();
            ALTER TABLE payout_items
                DROP CONSTRAINT payout_items_ended_check, DROP CONSTRAINT payout_items_reference_check, DROP COLUMN marked_by, DROP COLUMN marked_at;
            DROP TRIGGER money_approvals_account_guard ON money_approvals;
            DROP FUNCTION money_approvals_account_guard();
            ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_account_check, DROP COLUMN account_enc;
            ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check;
            ALTER TABLE money_approvals ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout','held_payment',
                'bank_panel','item_failed','payout_hold_lift','setting_value'));
            ALTER TABLE doctor_earnings DROP CONSTRAINT doctor_earnings_needs_decision_check, DROP COLUMN needs_decision_at;
            DROP INDEX money_differences_closed_index;
            DROP INDEX journal_lines_account_newest_index;
            DROP INDEX refunds_gateway_refund_ref_index;
            DROP INDEX wallet_payouts_gateway_refund_ref_index;
            DROP INDEX doctor_earnings_no_day_index;
            SQL);
    }
};
