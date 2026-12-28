<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Payments that a person must look at, and what our side needs to ask the bank again (plan-WP-13, 013005, G3 and decisions 7 to 15).
 *
 * - `on_hold`: the bank took money and something about it is not right (risk, amount, currency). A person decides: it becomes
 *   `paid` (released, or refused as unused money) or `closed` (nothing in whole taka is left). `closed` is the end.
 * - `gateway` + `practice`: a row of the practice bank says what it is; nothing ever asks the real bank about it.
 * - `confirmed_paisa`: what the bank says it took. Paid is what the bank confirmed, to the paisa. Only unused money may be written
 *   smaller: the paisa go back in the bank's panel.
 * - `unused_reason` stands exactly on paid money that buys nothing (`late_after_hold`); `unused_entry_id` is its entry.
 * - One open attempt per basket; one money of the bank in one row per payment company.
 * - `page_address_enc`: the page of the bank for a second tap. It is gone when the attempt ends.
 * - `compared_at`: when the bank last gave the night a readable answer about this paid payment. Everything a guard keeps still on a
 *   paid row stays still; this column moves.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE v_ids text;
            BEGIN
                SELECT string_agg(checkout_id::text, ', ') INTO v_ids FROM (SELECT checkout_id FROM payments
                    WHERE status IN ('initiated','pending') GROUP BY checkout_id HAVING count(*) > 1) x;
                IF v_ids IS NOT NULL THEN
                    RAISE EXCEPTION 'baskets with two open attempts: %', v_ids USING ERRCODE = 'check_violation';
                END IF;
            END $$;

            ALTER TABLE payments DROP CONSTRAINT payments_status_check, DROP CONSTRAINT payments_gateway_check,
                ADD COLUMN hold_reason text NULL,
                ADD COLUMN confirmed_paisa bigint NULL,
                ADD COLUMN session_key text NULL,
                ADD COLUMN page_address_enc text NULL,
                ADD COLUMN unused_reason text NULL,
                ADD COLUMN unused_entry_id uuid NULL,
                ADD COLUMN next_check_at timestamptz(6) NULL,
                ADD COLUMN checks smallint NOT NULL DEFAULT 0,
                ADD COLUMN compared_at timestamptz(6) NULL;
            UPDATE payments SET unused_reason = 'too_late' WHERE late_after_hold AND status IN ('paid','partially_refunded','refunded');
            SET CONSTRAINTS ALL IMMEDIATE;

            ALTER TABLE payments
                ADD CONSTRAINT payments_status_check CHECK (status IN
                    ('initiated','pending','on_hold','closed','paid','failed','cancelled','expired','refunded','partially_refunded')),
                ADD CONSTRAINT payments_gateway_check CHECK (gateway IN ('sslcommerz','practice')),
                ADD CONSTRAINT payments_hold_reason_check CHECK (hold_reason IN ('risk','amount','currency')),
                ADD CONSTRAINT payments_confirmed_paisa_check CHECK (confirmed_paisa >= 0),
                ADD CONSTRAINT payments_on_hold_check CHECK (status <> 'on_hold' OR (hold_reason IS NOT NULL AND confirmed_paisa IS NOT NULL)),
                ADD CONSTRAINT payments_confirmed_check CHECK (status NOT IN ('paid','partially_refunded','refunded') OR confirmed_paisa IS NULL
                    OR confirmed_paisa = amount_taka * 100 OR (late_after_hold AND confirmed_paisa > amount_taka * 100)),
                ADD CONSTRAINT payments_closed_check CHECK (status <> 'closed' OR (hold_reason IS NOT NULL AND hold_reason IN ('amount','currency')
                    AND confirmed_paisa IS NOT NULL AND confirmed_paisa < 100)),
                ADD CONSTRAINT payments_unused_reason_check CHECK (unused_reason IN
                    ('too_late','cancelled_before','paid_twice','basket_changed','held_refused')),
                ADD CONSTRAINT payments_unused_pair_check CHECK (status NOT IN ('paid','partially_refunded','refunded')
                    OR late_after_hold = (unused_reason IS NOT NULL)),
                ADD CONSTRAINT payments_unused_entry_check CHECK (unused_entry_id IS NULL OR unused_reason IS NOT NULL),
                ADD CONSTRAINT payments_page_address_check CHECK (page_address_enc IS NULL OR status IN ('initiated','pending')),
                ADD CONSTRAINT payments_checks_check CHECK (checks >= 0),
                ADD CONSTRAINT payments_unused_entry_id_foreign FOREIGN KEY (unused_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                ADD CONSTRAINT payments_unused_entry_id_unique UNIQUE (unused_entry_id),
                ADD CONSTRAINT payments_gateway_bank_tran_id_unique UNIQUE (gateway, gateway_bank_tran_id);

            -- Two taps, one page of the bank.
            CREATE UNIQUE INDEX payments_one_open_attempt_unique ON payments (checkout_id) WHERE status IN ('initiated','pending');
            -- Q: payments to ask the bank about.
            CREATE INDEX payments_next_check_at_index ON payments (next_check_at) WHERE next_check_at IS NOT NULL;
            -- Q: finance, the list of held payments.
            CREATE INDEX payments_on_hold_index ON payments (created_at) WHERE status = 'on_hold';
            -- Q: paid payments of some days: to compare with the bank, and to find those without a receipt.
            CREATE INDEX payments_paid_at_index ON payments (paid_at) WHERE status IN ('paid','partially_refunded','refunded');
            -- Q: paid and not compared with the bank yet. The night keeps its place as one id, and the ids stand in the order of time.
            CREATE INDEX payments_not_compared_index ON payments (id) WHERE compared_at IS NULL AND session_key IS NOT NULL
                AND status IN ('paid','partially_refunded','refunded');

            CREATE OR REPLACE FUNCTION payments_hold_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (OLD.hold_reason IS NOT NULL AND NEW.hold_reason IS DISTINCT FROM OLD.hold_reason)
                   OR (OLD.confirmed_paisa IS NOT NULL AND NEW.confirmed_paisa IS DISTINCT FROM OLD.confirmed_paisa) THEN
                    RAISE EXCEPTION 'payment %: why it was held and what the bank confirmed never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF (OLD.status IN ('paid','partially_refunded','refunded') AND NEW.unused_reason IS DISTINCT FROM OLD.unused_reason)
                   OR (OLD.unused_entry_id IS NOT NULL AND NEW.unused_entry_id IS DISTINCT FROM OLD.unused_entry_id) THEN
                    RAISE EXCEPTION 'payment %: why its money was not used and the entry of it never change', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND (OLD.status = 'closed'
                    OR (OLD.status = 'on_hold' AND NEW.status NOT IN ('paid','closed'))
                    OR (NEW.status = 'closed' AND OLD.status <> 'on_hold')) THEN
                    RAISE EXCEPTION 'payment %: a held payment becomes paid or closed, and closed is the end (% to %)', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payments_hold_guard BEFORE UPDATE ON payments
                FOR EACH ROW EXECUTE FUNCTION payments_hold_guard();

            CREATE OR REPLACE FUNCTION payments_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'payments: TRUNCATE refused (gateway records of money)' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.status IN ('on_hold','closed','paid','partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'payment % is %: it received money and is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            SELECT payments_assert_can_go_back();

            DROP TRIGGER payments_hold_guard ON payments;
            DROP FUNCTION payments_hold_guard();
            DROP INDEX payments_one_open_attempt_unique, payments_next_check_at_index, payments_on_hold_index, payments_paid_at_index,
                payments_not_compared_index;
            ALTER TABLE payments DROP CONSTRAINT payments_gateway_bank_tran_id_unique, DROP CONSTRAINT payments_on_hold_check,
                DROP CONSTRAINT payments_confirmed_check, DROP CONSTRAINT payments_closed_check, DROP CONSTRAINT payments_unused_pair_check,
                DROP CONSTRAINT payments_unused_entry_check, DROP CONSTRAINT payments_page_address_check,
                DROP CONSTRAINT payments_status_check, DROP CONSTRAINT payments_gateway_check;
            ALTER TABLE payments DROP COLUMN hold_reason, DROP COLUMN confirmed_paisa, DROP COLUMN session_key, DROP COLUMN page_address_enc,
                DROP COLUMN unused_reason, DROP COLUMN unused_entry_id, DROP COLUMN next_check_at, DROP COLUMN checks, DROP COLUMN compared_at,
                ADD CONSTRAINT payments_gateway_check CHECK (gateway IN ('sslcommerz')),
                ADD CONSTRAINT payments_status_check CHECK (status IN
                    ('initiated','pending','paid','failed','cancelled','expired','refunded','partially_refunded'));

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
            SQL);
    }
};
