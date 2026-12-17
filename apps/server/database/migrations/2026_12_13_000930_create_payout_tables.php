<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M08 doctor payouts and gateway settlement (spec/02 section 9; FR-PAY-06, 07, 10; RT-10, RT-28, RT-53):
 * withdrawal_requests, payout_runs, payout_items, settlement_imports, settlement_rows.
 *
 * withdrawal_requests
 * - Spec CHECKs and the one-open-request-per-doctor partial UNIQUE. Extra CHECKs: available and minimum >= 0.
 * - Plan R2: an approved or later request ('approved','in_payout','paid','failed') carries decided_by, decided_at
 *   and approval_entry_id. Extra: a rejected request has decided_at and reject_reason; an 'in_payout' or 'paid'
 *   request names its payout item.
 * - approval_entry_id UNIQUE (plan R5). UNIQUE (id, doctor_id, amount_taka) is the target of the payout item FK.
 * - The back pointer (payout_item_id, id) -> payout_items (id, withdrawal_request_id) (plan decision 4): a request
 *   only names the item that pays IT. Added after payout_items exists.
 * - withdrawal_requests_guard: requested -> approved | rejected | cancelled; approved -> in_payout | rejected |
 *   cancelled; in_payout -> paid | failed | approved (item taken out of a draft run) | rejected | cancelled;
 *   paid, failed, rejected, cancelled are final. A request cannot become rejected or cancelled while a payout item
 *   for it is 'pending' or 'paid' (R2, widened to 'paid'). A request becomes 'paid' only when its item is paid.
 *   Once it left 'requested', doctor, amount, available and minimum are frozen; approval_entry_id never changes
 *   once set.
 * - decided_by -> users SET NULL (plan decision 3); the R2 CHECK then refuses the user delete. Accepted: users are
 *   tombstoned, never deleted.
 *
 * payout_runs
 * - Spec CHECKs (two people), plus R2: a run that is approved or paid has approved_by. Extra: a paid run has
 *   paid_at.
 * - payout_runs_guard: draft -> approved | cancelled; approved -> paid | cancelled; paid, cancelled final.
 *   created_by never changes, approved_by never changes once set, total_taka and scheduled_for are frozen once the
 *   run left 'draft' (a second person approved THAT batch). An approved run cannot be cancelled once an item is
 *   paid, and cannot become paid while an item is pending.
 * - payout_runs_total_check (deferred constraint trigger, R2): at commit total_taka = sum of the run's items.
 *   It fires from the run (insert, total change) and from the items (insert, delete).
 *
 * payout_items
 * - Composite FK (withdrawal_request_id, doctor_id, amount_taka) -> withdrawal_requests (id, doctor_id,
 *   amount_taka) (plan decision 4): an item pays exactly its request's doctor and amount. UNIQUE (id,
 *   withdrawal_request_id) is the target of the back pointer. journal_entry_id UNIQUE (R5).
 * - payout_items_guard: an item is born 'pending', in a 'draft' run, for an 'approved' request (R2); items are
 *   removed only from a draft run; run, request, doctor and amount never change; pending -> paid | failed, both
 *   final; it becomes 'paid' only when its run is approved or paid (R2). Each check makes a no-op UPDATE of the
 *   request row and / or the run row first (WP-03 lesson), so a reject, a run approval or a second item racing it
 *   waits, or fails with a serialization error at REPEATABLE READ.
 *
 * settlement_imports / settlement_rows
 * - Extra CHECKs: gateway list as payments, period_end >= period_start, counts >= 0 and matched + mismatch <= rows,
 *   a matched row names its payment.
 * - R5: journal_entry_id UNIQUE; one matched settlement row per payment (partial UNIQUE).
 * - imported_by -> users RESTRICT, resolved_by -> users SET NULL (plan decision 3); file_id -> files RESTRICT.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE withdrawal_requests (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                doctor_id uuid NOT NULL,
                amount_taka bigint NOT NULL,
                available_at_request_taka bigint NOT NULL,
                minimum_taka_snapshot bigint NOT NULL,
                status text NOT NULL,
                decided_by uuid NULL,
                decided_at timestamptz(6) NULL,
                reject_reason text NULL,
                approval_entry_id uuid NULL,
                payout_item_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT withdrawal_requests_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT withdrawal_requests_decided_by_foreign FOREIGN KEY (decided_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT withdrawal_requests_approval_entry_id_foreign FOREIGN KEY (approval_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT withdrawal_requests_approval_entry_id_unique UNIQUE (approval_entry_id),
                CONSTRAINT withdrawal_requests_id_doctor_amount_unique UNIQUE (id, doctor_id, amount_taka),
                CONSTRAINT withdrawal_requests_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT withdrawal_requests_available_at_request_taka_check CHECK (available_at_request_taka >= 0),
                CONSTRAINT withdrawal_requests_minimum_taka_snapshot_check CHECK (minimum_taka_snapshot >= 0),
                CONSTRAINT withdrawal_requests_balance_check CHECK (
                    available_at_request_taka >= minimum_taka_snapshot AND amount_taka <= available_at_request_taka),
                CONSTRAINT withdrawal_requests_status_check CHECK (status IN
                    ('requested','approved','in_payout','paid','failed','rejected','cancelled')),
                CONSTRAINT withdrawal_requests_decision_check CHECK (status NOT IN ('approved','in_payout','paid','failed')
                    OR (decided_by IS NOT NULL AND decided_at IS NOT NULL AND approval_entry_id IS NOT NULL)),
                CONSTRAINT withdrawal_requests_rejected_check CHECK (status <> 'rejected'
                    OR (decided_at IS NOT NULL AND reject_reason IS NOT NULL)),
                CONSTRAINT withdrawal_requests_payout_item_check CHECK (status NOT IN ('in_payout','paid') OR payout_item_id IS NOT NULL)
            );
            -- One open request per doctor.
            CREATE UNIQUE INDEX withdrawal_requests_one_open_unique ON withdrawal_requests (doctor_id)
                WHERE status IN ('requested','approved','in_payout');
            CREATE INDEX withdrawal_requests_status_index ON withdrawal_requests (status, created_at);
            -- Full index: a doctor's requests (also serves the doctor_id foreign key for every status).
            CREATE INDEX withdrawal_requests_doctor_index ON withdrawal_requests (doctor_id, created_at DESC);
            CREATE INDEX withdrawal_requests_decided_by_index ON withdrawal_requests (decided_by) WHERE decided_by IS NOT NULL;
            CREATE INDEX withdrawal_requests_payout_item_index ON withdrawal_requests (payout_item_id) WHERE payout_item_id IS NOT NULL;

            CREATE TABLE payout_runs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                scheduled_for date NOT NULL,
                status text NOT NULL,
                created_by uuid NOT NULL,
                approved_by uuid NULL,
                paid_at timestamptz(6) NULL,
                total_taka bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT payout_runs_created_by_foreign FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT payout_runs_approved_by_foreign FOREIGN KEY (approved_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT payout_runs_status_check CHECK (status IN ('draft','approved','paid','cancelled')),
                CONSTRAINT payout_runs_two_people_check CHECK (approved_by IS NULL OR approved_by <> created_by),
                CONSTRAINT payout_runs_approved_check CHECK (status IN ('draft','cancelled') OR approved_by IS NOT NULL),
                CONSTRAINT payout_runs_paid_at_check CHECK (status <> 'paid' OR paid_at IS NOT NULL),
                CONSTRAINT payout_runs_total_taka_check CHECK (total_taka >= 0)
            );
            CREATE INDEX payout_runs_status_index ON payout_runs (status, scheduled_for);
            CREATE INDEX payout_runs_created_by_index ON payout_runs (created_by);
            CREATE INDEX payout_runs_approved_by_index ON payout_runs (approved_by) WHERE approved_by IS NOT NULL;

            CREATE TABLE payout_items (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                payout_run_id uuid NOT NULL,
                withdrawal_request_id uuid NOT NULL,
                doctor_id uuid NOT NULL,
                amount_taka bigint NOT NULL,
                method text NOT NULL,
                reference text NULL,
                status text NOT NULL,
                journal_entry_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT payout_items_payout_run_id_foreign FOREIGN KEY (payout_run_id) REFERENCES payout_runs (id) ON DELETE RESTRICT,
                CONSTRAINT payout_items_request_foreign FOREIGN KEY (withdrawal_request_id, doctor_id, amount_taka)
                    REFERENCES withdrawal_requests (id, doctor_id, amount_taka) ON DELETE RESTRICT,
                CONSTRAINT payout_items_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT payout_items_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT payout_items_withdrawal_request_id_unique UNIQUE (withdrawal_request_id),
                CONSTRAINT payout_items_run_doctor_unique UNIQUE (payout_run_id, doctor_id),
                CONSTRAINT payout_items_id_request_unique UNIQUE (id, withdrawal_request_id),
                CONSTRAINT payout_items_journal_entry_id_unique UNIQUE (journal_entry_id),
                CONSTRAINT payout_items_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT payout_items_method_check CHECK (method IN ('bank','mfs')),
                CONSTRAINT payout_items_status_check CHECK (status IN ('pending','paid','failed'))
            );
            CREATE INDEX payout_items_doctor_id_index ON payout_items (doctor_id);

            ALTER TABLE withdrawal_requests
                ADD CONSTRAINT withdrawal_requests_payout_item_foreign FOREIGN KEY (payout_item_id, id)
                    REFERENCES payout_items (id, withdrawal_request_id) ON DELETE RESTRICT;

            CREATE OR REPLACE FUNCTION withdrawal_requests_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_item_status text;
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT (
                        (OLD.status = 'requested' AND NEW.status IN ('approved','rejected','cancelled'))
                        OR (OLD.status = 'approved' AND NEW.status IN ('in_payout','rejected','cancelled'))
                        OR (OLD.status = 'in_payout' AND NEW.status IN ('paid','failed','approved','rejected','cancelled'))) THEN
                        RAISE EXCEPTION 'withdrawal request % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- The payout item insert makes a no-op UPDATE of this row, so this read and that insert are
                    -- serialised (repo CLAUDE.md, lock-only guards).
                    IF NEW.status IN ('rejected','cancelled','failed') AND EXISTS (
                        SELECT 1 FROM payout_items WHERE withdrawal_request_id = OLD.id AND status IN ('pending','paid')) THEN
                        RAISE EXCEPTION 'withdrawal request % has a pending or paid payout item and cannot be %', OLD.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- Verifier round 1: back to approved only while its item sits in a draft run (taken out of the run
                    -- before approval). The item itself is paid only while the request is in_payout (payout_items_guard).
                    IF NEW.status = 'approved' AND EXISTS (
                        SELECT 1 FROM payout_items i JOIN payout_runs r ON r.id = i.payout_run_id
                        WHERE i.withdrawal_request_id = OLD.id
                          AND (i.status = 'paid' OR (i.status = 'pending' AND r.status <> 'draft'))) THEN
                        RAISE EXCEPTION 'withdrawal request % has a pending or paid payout item and cannot be %', OLD.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status = 'paid' THEN
                        SELECT status INTO v_item_status FROM payout_items WHERE id = NEW.payout_item_id;
                        IF v_item_status IS DISTINCT FROM 'paid' THEN
                            RAISE EXCEPTION 'withdrawal request % can be paid only when its payout item is paid (it is %)', OLD.id,
                                coalesce(v_item_status, 'missing') USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                END IF;
                IF OLD.status <> 'requested' AND
                   (NEW.doctor_id, NEW.amount_taka, NEW.available_at_request_taka, NEW.minimum_taka_snapshot)
                   IS DISTINCT FROM (OLD.doctor_id, OLD.amount_taka, OLD.available_at_request_taka, OLD.minimum_taka_snapshot) THEN
                    RAISE EXCEPTION 'withdrawal request % is %: doctor and amounts are frozen', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.approval_entry_id IS NOT NULL AND NEW.approval_entry_id IS DISTINCT FROM OLD.approval_entry_id THEN
                    RAISE EXCEPTION 'withdrawal request %: its approval entry never changes', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER withdrawal_requests_guard BEFORE UPDATE ON withdrawal_requests
                FOR EACH ROW EXECUTE FUNCTION withdrawal_requests_guard();

            CREATE OR REPLACE FUNCTION payout_runs_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT (
                        (OLD.status = 'draft' AND NEW.status IN ('approved','cancelled'))
                        OR (OLD.status = 'approved' AND NEW.status IN ('paid','cancelled'))) THEN
                        RAISE EXCEPTION 'payout run % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- Items lock this row (no-op UPDATE) before they change, so these reads see every item.
                    IF NEW.status = 'cancelled' AND EXISTS (
                        SELECT 1 FROM payout_items WHERE payout_run_id = OLD.id AND status = 'paid') THEN
                        RAISE EXCEPTION 'payout run % has paid items and cannot be cancelled', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status = 'paid' AND EXISTS (
                        SELECT 1 FROM payout_items WHERE payout_run_id = OLD.id AND status = 'pending') THEN
                        RAISE EXCEPTION 'payout run % still has pending items and cannot be paid', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                IF NEW.created_by IS DISTINCT FROM OLD.created_by
                   OR (OLD.approved_by IS NOT NULL AND NEW.approved_by IS DISTINCT FROM OLD.approved_by) THEN
                    RAISE EXCEPTION 'payout run %: its maker and approver never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF OLD.status <> 'draft' AND (NEW.total_taka, NEW.scheduled_for) IS DISTINCT FROM (OLD.total_taka, OLD.scheduled_for) THEN
                    RAISE EXCEPTION 'payout run % is %: the approved batch is frozen', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_runs_guard BEFORE UPDATE ON payout_runs
                FOR EACH ROW EXECUTE FUNCTION payout_runs_guard();

            CREATE OR REPLACE FUNCTION payout_runs_assert_total(p_run uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                v_total bigint;
                v_items bigint;
            BEGIN
                SELECT total_taka INTO v_total FROM payout_runs WHERE id = p_run;
                IF NOT FOUND THEN
                    RETURN;
                END IF;
                SELECT coalesce(sum(amount_taka), 0) INTO v_items FROM payout_items WHERE payout_run_id = p_run;
                IF v_items <> v_total THEN
                    RAISE EXCEPTION 'payout run % total is % taka but its items sum to % taka', p_run, v_total, v_items
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION payout_runs_total_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_TABLE_NAME = 'payout_runs' THEN
                    PERFORM payout_runs_assert_total(NEW.id);
                ELSIF TG_OP = 'DELETE' THEN
                    PERFORM payout_runs_assert_total(OLD.payout_run_id);
                ELSE
                    PERFORM payout_runs_assert_total(NEW.payout_run_id);
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER payout_runs_total_check AFTER INSERT OR UPDATE OF total_taka ON payout_runs
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION payout_runs_total_check();
            CREATE CONSTRAINT TRIGGER payout_items_total_check AFTER INSERT OR DELETE ON payout_items
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION payout_runs_total_check();

            CREATE OR REPLACE FUNCTION payout_items_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_request_status text;
                v_run_status text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status <> 'pending' THEN
                        RAISE EXCEPTION 'a payout item is created pending, not %', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    -- No-op UPDATEs, not only locks (repo CLAUDE.md): a reject of the request, an approval of the run
                    -- or a second item of the run in flight waits for this transaction.
                    UPDATE withdrawal_requests SET updated_at = updated_at WHERE id = NEW.withdrawal_request_id
                        RETURNING status INTO v_request_status;
                    IF FOUND AND v_request_status <> 'approved' THEN
                        RAISE EXCEPTION 'withdrawal request % is %, only an approved request can be paid out', NEW.withdrawal_request_id, v_request_status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    UPDATE payout_runs SET updated_at = updated_at WHERE id = NEW.payout_run_id RETURNING status INTO v_run_status;
                    IF FOUND AND v_run_status <> 'draft' THEN
                        RAISE EXCEPTION 'payout run % is %: items are added only to a draft run', NEW.payout_run_id, v_run_status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    UPDATE payout_runs SET updated_at = updated_at WHERE id = OLD.payout_run_id RETURNING status INTO v_run_status;
                    IF FOUND AND v_run_status <> 'draft' THEN
                        RAISE EXCEPTION 'payout run % is %: items are removed only from a draft run', OLD.payout_run_id, v_run_status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF (NEW.payout_run_id, NEW.withdrawal_request_id, NEW.doctor_id, NEW.amount_taka)
                   IS DISTINCT FROM (OLD.payout_run_id, OLD.withdrawal_request_id, OLD.doctor_id, OLD.amount_taka) THEN
                    RAISE EXCEPTION 'payout item %: run, request, doctor and amount never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT (OLD.status = 'pending' AND NEW.status IN ('paid','failed')) THEN
                        RAISE EXCEPTION 'payout item % may not move from % to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.status = 'paid' THEN
                        UPDATE withdrawal_requests SET updated_at = updated_at WHERE id = NEW.withdrawal_request_id
                            RETURNING status INTO v_request_status;
                        IF v_request_status IS DISTINCT FROM 'in_payout' THEN
                            RAISE EXCEPTION 'payout item % cannot be paid while its request % is %', OLD.id, NEW.withdrawal_request_id,
                                coalesce(v_request_status, 'missing') USING ERRCODE = 'check_violation';
                        END IF;
                        UPDATE payout_runs SET updated_at = updated_at WHERE id = NEW.payout_run_id RETURNING status INTO v_run_status;
                        IF v_run_status NOT IN ('approved','paid') THEN
                            RAISE EXCEPTION 'payout item % cannot be paid while its run % is %', OLD.id, NEW.payout_run_id, v_run_status
                                USING ERRCODE = 'check_violation';
                        END IF;
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_items_guard BEFORE INSERT OR UPDATE OR DELETE ON payout_items
                FOR EACH ROW EXECUTE FUNCTION payout_items_guard();

            CREATE TABLE settlement_imports (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                gateway text NOT NULL,
                period_start date NOT NULL,
                period_end date NOT NULL,
                file_id uuid NOT NULL,
                imported_by uuid NOT NULL,
                row_count integer NOT NULL,
                matched_count integer NOT NULL,
                mismatch_count integer NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT settlement_imports_file_id_foreign FOREIGN KEY (file_id) REFERENCES files (id) ON DELETE RESTRICT,
                CONSTRAINT settlement_imports_imported_by_foreign FOREIGN KEY (imported_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT settlement_imports_gateway_check CHECK (gateway IN ('sslcommerz')),
                CONSTRAINT settlement_imports_period_check CHECK (period_end >= period_start),
                CONSTRAINT settlement_imports_counts_check CHECK (
                    row_count >= 0 AND matched_count >= 0 AND mismatch_count >= 0 AND matched_count + mismatch_count <= row_count)
            );
            CREATE INDEX settlement_imports_file_id_index ON settlement_imports (file_id);
            CREATE INDEX settlement_imports_imported_by_index ON settlement_imports (imported_by);
            CREATE INDEX settlement_imports_period_index ON settlement_imports (gateway, period_start);

            CREATE TABLE settlement_rows (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                import_id uuid NOT NULL,
                tran_id text NOT NULL,
                amount_taka bigint NOT NULL,
                fee_taka bigint NOT NULL,
                settled_on date NULL,
                payment_id uuid NULL,
                journal_entry_id uuid NULL,
                match_status text NOT NULL,
                resolved_by uuid NULL,
                resolution_note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT settlement_rows_import_id_foreign FOREIGN KEY (import_id) REFERENCES settlement_imports (id) ON DELETE CASCADE,
                CONSTRAINT settlement_rows_payment_id_foreign FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE RESTRICT,
                CONSTRAINT settlement_rows_journal_entry_id_foreign FOREIGN KEY (journal_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT settlement_rows_resolved_by_foreign FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE SET NULL,
                CONSTRAINT settlement_rows_journal_entry_id_unique UNIQUE (journal_entry_id),
                CONSTRAINT settlement_rows_fee_taka_check CHECK (fee_taka >= 0),
                CONSTRAINT settlement_rows_match_status_check CHECK (match_status IN
                    ('matched','amount_mismatch','missing_payment','missing_in_gateway','duplicate')),
                CONSTRAINT settlement_rows_matched_payment_check CHECK (match_status <> 'matched' OR payment_id IS NOT NULL)
            );
            -- Plan R5: a payment is settled by at most one matched row (no double posting of row 5).
            CREATE UNIQUE INDEX settlement_rows_matched_payment_unique ON settlement_rows (payment_id) WHERE match_status = 'matched';
            -- Q: recon queue.
            CREATE INDEX settlement_rows_queue_index ON settlement_rows (match_status) WHERE match_status <> 'matched';
            CREATE INDEX settlement_rows_tran_id_index ON settlement_rows (tran_id);
            CREATE INDEX settlement_rows_import_id_index ON settlement_rows (import_id);
            CREATE INDEX settlement_rows_payment_id_index ON settlement_rows (payment_id) WHERE payment_id IS NOT NULL;
            CREATE INDEX settlement_rows_resolved_by_index ON settlement_rows (resolved_by) WHERE resolved_by IS NOT NULL;

            -- Verifier round 2: money records are never emptied in bulk (payments, refunds and dues refuse it too).
            CREATE OR REPLACE FUNCTION payouts_no_truncate() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '%: TRUNCATE refused (payout and settlement records)', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE TRIGGER withdrawal_requests_no_truncate BEFORE TRUNCATE ON withdrawal_requests FOR EACH STATEMENT EXECUTE FUNCTION payouts_no_truncate();
            CREATE TRIGGER payout_runs_no_truncate BEFORE TRUNCATE ON payout_runs FOR EACH STATEMENT EXECUTE FUNCTION payouts_no_truncate();
            CREATE TRIGGER payout_items_no_truncate BEFORE TRUNCATE ON payout_items FOR EACH STATEMENT EXECUTE FUNCTION payouts_no_truncate();
            CREATE TRIGGER settlement_imports_no_truncate BEFORE TRUNCATE ON settlement_imports FOR EACH STATEMENT EXECUTE FUNCTION payouts_no_truncate();
            CREATE TRIGGER settlement_rows_no_truncate BEFORE TRUNCATE ON settlement_rows FOR EACH STATEMENT EXECUTE FUNCTION payouts_no_truncate();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS settlement_rows;
            DROP TABLE IF EXISTS settlement_imports;
            ALTER TABLE IF EXISTS withdrawal_requests DROP CONSTRAINT IF EXISTS withdrawal_requests_payout_item_foreign;
            DROP TABLE IF EXISTS payout_items;
            DROP TABLE IF EXISTS payout_runs;
            DROP TABLE IF EXISTS withdrawal_requests;
            DROP FUNCTION IF EXISTS payout_items_guard();
            DROP FUNCTION IF EXISTS payout_runs_total_check();
            DROP FUNCTION IF EXISTS payout_runs_assert_total(uuid);
            DROP FUNCTION IF EXISTS payout_runs_guard();
            DROP FUNCTION IF EXISTS withdrawal_requests_guard();
            DROP FUNCTION IF EXISTS payouts_no_truncate();
            SQL);
    }
};
