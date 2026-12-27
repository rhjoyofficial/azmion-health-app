<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The words and the time of the ledger for payments (plan-WP-13, 013000).
 *
 * - `journal_entries.kind`: nine new kinds. EntryKind holds the same list. The new accounts (2210, 2220, 5140, 5150) are rows:
 *   ChartOfAccountsSeeder and LedgerAccounts open them.
 * - `journal_lines.occurred_at`: the time of the entry on each of its lines, so that the lines can be split by year later without
 *   touching an old row. The trigger fills it in when a line comes without it (older code) and refuses another time.
 * - G6: `1000-bank` may stand below zero. The books do not know the money the company had before they began, so wallet money
 *   could never leave before the first bank file was read. The same list stands in LedgerPoster::MAY_GO_NEGATIVE.
 * - `payments_assert_can_go_back()`: the question every down() of 013000 to 013015 asks first. It counts the rows the old rules
 *   would refuse or misread and stops with the counts. It skips what is gone already, so each step may ask the whole question.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Events of rows that this transaction made would block the ALTER TABLEs.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            ALTER TABLE journal_entries DROP CONSTRAINT journal_entries_kind_check;
            ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_kind_check CHECK (kind IN (
                'checkout_settled', 'fee_split', 'earnings_released', 'gateway_settlement', 'refund',
                'wallet_topup', 'service_order', 'fee_difference', 'due_settled', 'due_waived', 'no_show_fee',
                'payout_approved', 'payout_paid', 'payout_failed', 'token_earn', 'token_expire',
                'invite_reward', 'correction',
                'wallet_held', 'wallet_released', 'payment_unused', 'refund_sent', 'shift_pay',
                'wallet_adjusted', 'wallet_payout', 'wallet_payout_sent', 'wallet_payout_failed'));

            ALTER TABLE journal_lines ADD COLUMN occurred_at timestamptz(6) NULL;
            -- The one statement that writes on posted lines. The guard is off for it alone, inside this transaction.
            ALTER TABLE journal_lines DISABLE TRIGGER journal_lines_append_only;
            UPDATE journal_lines l SET occurred_at = e.occurred_at FROM journal_entries e WHERE e.id = l.entry_id;
            ALTER TABLE journal_lines ENABLE TRIGGER journal_lines_append_only;
            ALTER TABLE journal_lines ALTER COLUMN occurred_at SET NOT NULL;

            CREATE OR REPLACE FUNCTION journal_lines_same_transaction() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                e record;
            BEGIN
                SELECT created_at, occurred_at INTO e FROM journal_entries WHERE id = NEW.entry_id;
                IF e.created_at IS DISTINCT FROM now() THEN
                    RAISE EXCEPTION 'journal entry %: lines can only be added in the transaction that created it', NEW.entry_id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                NEW.occurred_at := coalesce(NEW.occurred_at, e.occurred_at);
                IF NEW.occurred_at IS DISTINCT FROM e.occurred_at THEN
                    RAISE EXCEPTION 'journal entry %: a line has the time of its entry (%), not %', NEW.entry_id, e.occurred_at, NEW.occurred_at
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION ledger_balances_refuse_negative() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.balance < 0 AND (SELECT code FROM ledger_accounts WHERE id = NEW.account_id)
                    NOT IN ('1000-bank', '1100-gateway-clearing', '2110-doctor-payable-available') THEN
                    RAISE EXCEPTION 'ledger account % may not go below zero (balance %)', NEW.account_id, NEW.balance
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION payments_assert_can_go_back() RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                q record;
                n bigint;
                v_words text := '';
            BEGIN
                FOR q IN SELECT * FROM (VALUES
                    ('payments', 'hold_reason', 'payments on hold or closed',
                        $q$SELECT 1 FROM payments WHERE status IN ('on_hold','closed')$q$),
                    ('payments', 'hold_reason', 'payments of the practice bank',
                        $q$SELECT 1 FROM payments WHERE gateway = 'practice'$q$),
                    ('patient_dues', 'netted_taka', 'netted dues',
                        $q$SELECT 1 FROM patient_dues WHERE netted_taka > 0$q$),
                    ('refunds', 'status', 'debts in several baskets',
                        $q$SELECT 1 FROM refunds WHERE status NOT IN ('failed','rejected') AND reason_code NOT IN ('complaint','admin')
                           GROUP BY reason_code, cause_ref HAVING count(*) > 1$q$),
                    ('refunds', 'status', 'baskets with more wallet refunds than wallet used',
                        $q$SELECT 1 FROM refunds r JOIN checkouts c ON c.id = r.checkout_id WHERE r.status NOT IN ('failed','rejected')
                           GROUP BY c.id HAVING sum(r.wallet_taka) > c.wallet_used_taka$q$),
                    ('refunds', 'status', 'late payments refunded into the wallet',
                        $q$SELECT 1 FROM refunds r JOIN payments p ON p.id = r.payment_id
                           WHERE p.late_after_hold AND r.cash_taka <> r.amount_taka AND r.status NOT IN ('failed','rejected')$q$),
                    ('refunds', 'status', 'refunds with a new reason',
                        $q$SELECT 1 FROM refunds WHERE reason_code NOT IN ('doctor_no_show','patient_cancel','reschedule_rule','call_not_enough',
                           'fee_difference','instant_queue_timeout','hold_expired_paid','consent_refused','unable_to_complete','complaint','admin')$q$),
                    ('bookings', 'refund_reason', 'bookings with a new refund reason',
                        $q$SELECT 1 FROM bookings WHERE refund_reason IN ('call_not_enough','consent_refused','call_not_started')$q$),
                    ('refund_requests', 'id', 'requests for money back', $q$SELECT 1 FROM refund_requests$q$),
                    ('money_approvals', 'id', 'requests for a second person', $q$SELECT 1 FROM money_approvals$q$),
                    ('doctor_earnings', 'id', 'earnings of doctors', $q$SELECT 1 FROM doctor_earnings$q$),
                    ('money_differences', 'id', 'money differences', $q$SELECT 1 FROM money_differences$q$),
                    ('invoices', 'number', 'papers with other letters than RCT, INV, CRN',
                        $q$SELECT 1 FROM invoices WHERE number NOT LIKE CASE kind WHEN 'receipt' THEN 'RCT-%' WHEN 'invoice' THEN 'INV-%' ELSE 'CRN-%' END$q$),
                    ('journal_entries', 'kind', 'entries of a new kind',
                        $q$SELECT 1 FROM journal_entries WHERE kind IN ('wallet_held','wallet_released','payment_unused','refund_sent',
                           'shift_pay','wallet_adjusted','wallet_payout','wallet_payout_sent','wallet_payout_failed')$q$),
                    ('journal_lines', 'id', 'lines on a new account',
                        $q$SELECT 1 FROM journal_lines l JOIN ledger_accounts a ON a.id = l.account_id
                           WHERE a.code IN ('2210-refunds-owed','2220-patient-wallet-held','5140-duty-hours','5150-goodwill')$q$),
                    ('ledger_balances', 'balance', 'bank accounts below zero',
                        $q$SELECT 1 FROM ledger_balances b JOIN ledger_accounts a ON a.id = b.account_id WHERE a.code = '1000-bank' AND b.balance < 0$q$)
                ) AS t(tab, col, words, sql) LOOP
                    CONTINUE WHEN NOT EXISTS (SELECT 1 FROM information_schema.columns
                        WHERE table_schema = current_schema() AND table_name = q.tab AND column_name = q.col);
                    EXECUTE 'SELECT count(*) FROM (' || q.sql || ') x' INTO n;
                    IF n > 0 THEN
                        v_words := v_words || n || ' ' || q.words || '; ';
                    END IF;
                END LOOP;
                IF v_words <> '' THEN
                    RAISE EXCEPTION 'cannot go back: %', v_words USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            SELECT payments_assert_can_go_back();
            DROP FUNCTION payments_assert_can_go_back();

            DELETE FROM ledger_accounts WHERE code IN ('2210-refunds-owed','2220-patient-wallet-held','5140-duty-hours','5150-goodwill');

            CREATE OR REPLACE FUNCTION ledger_balances_refuse_negative() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.balance < 0 AND (SELECT code FROM ledger_accounts WHERE id = NEW.account_id)
                    NOT IN ('1100-gateway-clearing', '2110-doctor-payable-available') THEN
                    RAISE EXCEPTION 'ledger account % may not go below zero (balance %)', NEW.account_id, NEW.balance
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_lines_same_transaction() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (SELECT created_at FROM journal_entries WHERE id = NEW.entry_id) IS DISTINCT FROM now() THEN
                    RAISE EXCEPTION 'journal entry %: lines can only be added in the transaction that created it', NEW.entry_id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            ALTER TABLE journal_lines DROP COLUMN occurred_at;

            ALTER TABLE journal_entries DROP CONSTRAINT journal_entries_kind_check;
            ALTER TABLE journal_entries ADD CONSTRAINT journal_entries_kind_check CHECK (kind IN (
                'checkout_settled', 'fee_split', 'earnings_released', 'gateway_settlement', 'refund',
                'wallet_topup', 'service_order', 'fee_difference', 'due_settled', 'due_waived', 'no_show_fee',
                'payout_approved', 'payout_paid', 'payout_failed', 'token_earn', 'token_expire',
                'invite_reward', 'correction'));
            SQL);
    }
};
