<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a doctor's balance is made of, what does not fit, and how far a night has come (plan-WP-13, 013015; decisions 20, 37, 41, 42).
 *
 * - `doctor_earnings`: one row per paid consult and doctor, one per paid duty shift. The share never changes; what a refund takes
 *   back and the base of it only grow. `ended_at`: the booking went to another doctor. 2100 is the sum of the rows not released.
 * - `money_differences`: one list of what the bank, our rows and the books do not agree about. One open row per kind and subject.
 *   `paper`: the lines of a paper do not add up; a receipt paid by the wallet alone names neither a payment nor a refund.
 * - `night_runs`: the place of a nightly run, so that a stopped night goes on where it stood. `busy_until`: somebody works on it until
 *   then. `not_asked`: how many the bank gave no answer about.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            CREATE TABLE doctor_earnings (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                doctor_id uuid NOT NULL,
                kind text NOT NULL,
                booking_id uuid NULL,
                duty_shift_id uuid NULL,
                share_taka bigint NOT NULL,
                clawed_back_taka bigint NOT NULL DEFAULT 0,
                base_taka bigint NOT NULL DEFAULT 0,
                earned_at timestamptz(6) NOT NULL,
                release_at timestamptz(6) NULL,
                released_at timestamptz(6) NULL,
                ended_at timestamptz(6) NULL,
                posted_entry_id uuid NULL,
                released_entry_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT doctor_earnings_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_earnings_booking_id_foreign FOREIGN KEY (booking_id) REFERENCES bookings (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_earnings_duty_shift_id_foreign FOREIGN KEY (duty_shift_id) REFERENCES duty_shifts (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_earnings_posted_entry_id_foreign FOREIGN KEY (posted_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_earnings_released_entry_id_foreign FOREIGN KEY (released_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT doctor_earnings_shift_unique UNIQUE (duty_shift_id, doctor_id),
                CONSTRAINT doctor_earnings_kind_check CHECK (kind IN ('consult','shift')),
                CONSTRAINT doctor_earnings_subject_check CHECK ((kind = 'consult') = (booking_id IS NOT NULL)
                    AND (kind = 'shift') = (duty_shift_id IS NOT NULL)),
                CONSTRAINT doctor_earnings_share_check CHECK (share_taka >= 0),
                CONSTRAINT doctor_earnings_clawed_back_check CHECK (clawed_back_taka >= 0 AND clawed_back_taka <= share_taka),
                CONSTRAINT doctor_earnings_base_check CHECK (base_taka >= 0),
                CONSTRAINT doctor_earnings_posted_check CHECK (posted_entry_id IS NOT NULL OR share_taka = 0),
                CONSTRAINT doctor_earnings_released_check CHECK (released_at IS NOT NULL OR released_entry_id IS NULL)
            );
            CREATE UNIQUE INDEX doctor_earnings_one_per_booking_unique ON doctor_earnings (booking_id) WHERE kind = 'consult' AND ended_at IS NULL;
            CREATE INDEX doctor_earnings_booking_id_index ON doctor_earnings (booking_id) WHERE booking_id IS NOT NULL;
            -- Q: earnings to release.
            CREATE INDEX doctor_earnings_release_index ON doctor_earnings (release_at) WHERE released_at IS NULL AND release_at IS NOT NULL;
            -- Q: earnings of a doctor, newest first.
            CREATE INDEX doctor_earnings_doctor_index ON doctor_earnings (doctor_id, earned_at DESC, id DESC);
            -- Q: what is not released yet, per doctor: compared with 2100 every night.
            CREATE INDEX doctor_earnings_not_released_index ON doctor_earnings (doctor_id) WHERE released_at IS NULL;
            CREATE INDEX doctor_earnings_posted_entry_id_index ON doctor_earnings (posted_entry_id) WHERE posted_entry_id IS NOT NULL;
            CREATE INDEX doctor_earnings_released_entry_id_index ON doctor_earnings (released_entry_id) WHERE released_entry_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION doctor_earnings_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP IN ('DELETE','TRUNCATE') THEN
                    RAISE EXCEPTION 'doctor_earnings: a row of earned money is never removed' USING ERRCODE = 'restrict_violation';
                END IF;
                -- Money never leaves the sum "not released" without its entry. No entry only when nothing is left to release.
                IF NEW.released_at IS NOT NULL AND NEW.released_entry_id IS NULL AND NEW.share_taka > NEW.clawed_back_taka
                   AND (TG_OP = 'INSERT' OR OLD.released_at IS NULL) THEN
                    RAISE EXCEPTION 'earning %: a share of which something is left is released with its entry', NEW.id USING ERRCODE = 'check_violation';
                END IF;
                -- After a pass the first doctor keeps nothing (P9, P10), and only a waiting share can be passed (plan-WP-13 decision 32).
                IF NEW.ended_at IS NOT NULL AND (NEW.clawed_back_taka <> NEW.share_taka OR NEW.released_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'earning %: the booking went to another doctor, so all of the share is taken back and nothing is released', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    RETURN NEW;
                END IF;
                IF (NEW.doctor_id, NEW.kind, NEW.booking_id, NEW.duty_shift_id, NEW.share_taka, NEW.earned_at, NEW.posted_entry_id)
                   IS DISTINCT FROM (OLD.doctor_id, OLD.kind, OLD.booking_id, OLD.duty_shift_id, OLD.share_taka, OLD.earned_at, OLD.posted_entry_id)
                   OR NEW.clawed_back_taka < OLD.clawed_back_taka OR NEW.base_taka < OLD.base_taka
                   OR (OLD.released_at IS NOT NULL AND (NEW.released_at, NEW.released_entry_id) IS DISTINCT FROM (OLD.released_at, OLD.released_entry_id))
                   OR (OLD.ended_at IS NOT NULL AND NEW.ended_at IS DISTINCT FROM OLD.ended_at) THEN
                    RAISE EXCEPTION 'earning %: the share never changes, what was taken back and its base only grow, a release or an end is final', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER doctor_earnings_guard BEFORE INSERT OR UPDATE OR DELETE ON doctor_earnings
                FOR EACH ROW EXECUTE FUNCTION doctor_earnings_guard();
            CREATE TRIGGER doctor_earnings_no_truncate BEFORE TRUNCATE ON doctor_earnings
                FOR EACH STATEMENT EXECUTE FUNCTION doctor_earnings_guard();

            CREATE TABLE money_differences (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                kind text NOT NULL,
                payment_id uuid NULL,
                refund_id uuid NULL,
                settlement_row_id uuid NULL,
                ledger_account_id uuid NULL,
                invoice_id uuid NULL,
                expected_paisa bigint NULL,
                found_paisa bigint NULL,
                found_at timestamptz(6) NOT NULL,
                last_seen_at timestamptz(6) NOT NULL,
                status text NOT NULL DEFAULT 'open',
                solved_by uuid NULL,
                solved_at timestamptz(6) NULL,
                note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT money_differences_payment_id_foreign FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_refund_id_foreign FOREIGN KEY (refund_id) REFERENCES refunds (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_settlement_row_id_foreign FOREIGN KEY (settlement_row_id) REFERENCES settlement_rows (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_ledger_account_id_foreign FOREIGN KEY (ledger_account_id) REFERENCES ledger_accounts (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_invoice_id_foreign FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_solved_by_foreign FOREIGN KEY (solved_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT money_differences_kind_check CHECK (kind IN ('bank_only','ours_only','amount','twice','refund_unknown',
                    'unused_waits','refund_amount','ledger','paper')),
                CONSTRAINT money_differences_status_check CHECK (status IN ('open','solved','gone')),
                CONSTRAINT money_differences_subject_check CHECK (num_nonnulls(payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id) >= 1),
                CONSTRAINT money_differences_solved_check CHECK (
                    (status <> 'solved' AND solved_by IS NULL)
                    OR (status = 'solved' AND solved_by IS NOT NULL AND solved_at IS NOT NULL AND coalesce(char_length(btrim(note)), 0) >= 10)),
                CONSTRAINT money_differences_seen_check CHECK (last_seen_at >= found_at)
            );
            CREATE UNIQUE INDEX money_differences_one_open_unique
                ON money_differences (kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id) NULLS NOT DISTINCT WHERE status = 'open';
            -- Q: open differences, oldest first.
            CREATE INDEX money_differences_open_index ON money_differences (found_at) WHERE status = 'open';
            CREATE INDEX money_differences_payment_id_index ON money_differences (payment_id) WHERE payment_id IS NOT NULL;
            CREATE INDEX money_differences_refund_id_index ON money_differences (refund_id) WHERE refund_id IS NOT NULL;
            CREATE INDEX money_differences_settlement_row_id_index ON money_differences (settlement_row_id) WHERE settlement_row_id IS NOT NULL;
            CREATE INDEX money_differences_ledger_account_id_index ON money_differences (ledger_account_id) WHERE ledger_account_id IS NOT NULL;
            CREATE INDEX money_differences_invoice_id_index ON money_differences (invoice_id) WHERE invoice_id IS NOT NULL;
            CREATE INDEX money_differences_solved_by_index ON money_differences (solved_by) WHERE solved_by IS NOT NULL;

            CREATE TABLE night_runs (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                night date NOT NULL,
                part text NOT NULL,
                last_id uuid NULL,
                -- A payment or a refund, whichever this part goes through: no foreign key.
                stopped_at_id uuid NULL,
                asked integer NOT NULL DEFAULT 0,
                not_asked integer NOT NULL DEFAULT 0,
                busy_until timestamptz(6) NULL,
                started_at timestamptz(6) NOT NULL,
                moved_at timestamptz(6) NOT NULL,
                finished_at timestamptz(6) NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT night_runs_night_part_unique UNIQUE (night, part),
                CONSTRAINT night_runs_part_check CHECK (part IN ('paid','payments','refunds','wallet_payouts','sums')),
                CONSTRAINT night_runs_asked_check CHECK (asked >= 0),
                CONSTRAINT night_runs_not_asked_check CHECK (not_asked >= 0)
            );
            SQL);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            SELECT payments_assert_can_go_back();
            DROP TABLE night_runs;
            DROP TABLE money_differences;
            DROP TABLE doctor_earnings;
            DROP FUNCTION doctor_earnings_guard();
            SQL);
    }
};
