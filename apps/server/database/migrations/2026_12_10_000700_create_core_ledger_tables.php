<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Ledger tables (spec/02 section 9; RT-01, RT-02, FR-PAY-08). Written in SQL because the safety lives in the
 * database: CHECK lists, the append-only triggers and the balance trigger that fires at COMMIT.
 * Only App\Core\Ledger\LedgerPoster writes these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE ledger_accounts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                book text NOT NULL CHECK (book IN ('money_bdt', 'reward_tokens')),
                code text NOT NULL,
                name text NOT NULL,
                type text NOT NULL CHECK (type IN ('asset', 'liability', 'equity', 'revenue', 'expense')),
                owner_type text NULL CHECK (owner_type IN ('user', 'doctor', 'partner')),
                owner_id uuid NULL,
                is_active boolean NOT NULL DEFAULT true,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT ledger_accounts_book_code_owner_unique UNIQUE NULLS NOT DISTINCT (book, code, owner_type, owner_id),
                CONSTRAINT ledger_accounts_owner_pair CHECK ((owner_type IS NULL) = (owner_id IS NULL)),
                CONSTRAINT ledger_accounts_token_codes CHECK ((book = 'reward_tokens') = (code LIKE 'T%'))
            );

            -- An account's identity never changes once created (a new type would flip the sign of its balance).
            -- Only name and is_active may be edited.
            CREATE OR REPLACE FUNCTION ledger_accounts_keep_identity() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF (NEW.id, NEW.book, NEW.code, NEW.type, NEW.owner_type, NEW.owner_id)
                    IS DISTINCT FROM (OLD.id, OLD.book, OLD.code, OLD.type, OLD.owner_type, OLD.owner_id) THEN
                    RAISE EXCEPTION 'ledger account %: only name and is_active may change', OLD.code
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER ledger_accounts_keep_identity BEFORE UPDATE ON ledger_accounts
                FOR EACH ROW EXECUTE FUNCTION ledger_accounts_keep_identity();

            CREATE TABLE journal_entries (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                book text NOT NULL CHECK (book IN ('money_bdt', 'reward_tokens')),
                seq bigint GENERATED ALWAYS AS IDENTITY,
                kind text NOT NULL CHECK (kind IN (
                    'checkout_settled', 'fee_split', 'earnings_released', 'gateway_settlement', 'refund',
                    'wallet_topup', 'service_order', 'fee_difference', 'due_settled', 'due_waived', 'no_show_fee',
                    'payout_approved', 'payout_paid', 'payout_failed', 'token_earn', 'token_expire',
                    'invite_reward', 'correction'
                )),
                business_ref uuid NULL,
                source_type text NOT NULL,
                source_id uuid NOT NULL,
                occurred_at timestamptz NOT NULL,
                memo text NULL,
                reverses_entry_id uuid NULL REFERENCES journal_entries (id) ON DELETE RESTRICT,
                created_by uuid NULL REFERENCES users (id) ON DELETE RESTRICT,
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT journal_entries_seq_unique UNIQUE (seq),
                CONSTRAINT journal_entries_reversal_is_correction CHECK (reverses_entry_id IS NULL OR kind = 'correction')
            );
            CREATE UNIQUE INDEX journal_entries_reverses_entry_id_unique
                ON journal_entries (reverses_entry_id) WHERE reverses_entry_id IS NOT NULL;
            CREATE INDEX journal_entries_source_index ON journal_entries (source_type, source_id);
            CREATE INDEX journal_entries_occurred_at_index ON journal_entries (occurred_at);
            CREATE INDEX journal_entries_created_by_index ON journal_entries (created_by) WHERE created_by IS NOT NULL;

            CREATE TABLE journal_lines (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                entry_id uuid NOT NULL REFERENCES journal_entries (id) ON DELETE RESTRICT,
                account_id uuid NOT NULL REFERENCES ledger_accounts (id) ON DELETE RESTRICT,
                debit_amount bigint NOT NULL DEFAULT 0 CHECK (debit_amount >= 0),
                credit_amount bigint NOT NULL DEFAULT 0 CHECK (credit_amount >= 0),
                created_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT journal_lines_one_side CHECK ((debit_amount > 0) <> (credit_amount > 0))
            );
            CREATE INDEX journal_lines_account_entry_index ON journal_lines (account_id, entry_id);
            CREATE INDEX journal_lines_entry_index ON journal_lines (entry_id);

            CREATE TABLE ledger_balances (
                account_id uuid PRIMARY KEY REFERENCES ledger_accounts (id) ON DELETE RESTRICT,
                balance bigint NOT NULL,
                last_entry_id uuid NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now()
            );

            -- Append-only (NFR-09): entries and lines are never edited; a mistake is fixed by a new 'correction' entry.
            CREATE TRIGGER journal_entries_append_only BEFORE UPDATE OR DELETE ON journal_entries
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER journal_lines_append_only BEFORE UPDATE OR DELETE ON journal_lines
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            -- TRUNCATE skips row triggers: refuse it per table. ledger_balances is kept by LedgerPoster only;
            -- emptying it would lose every balance (BalanceAudit could rebuild it, nothing should need to).
            CREATE TRIGGER journal_entries_no_truncate BEFORE TRUNCATE ON journal_entries
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER journal_lines_no_truncate BEFORE TRUNCATE ON journal_lines
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER ledger_balances_no_truncate BEFORE TRUNCATE ON ledger_balances
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();

            -- The entry's created_at is always the transaction time. That lets the line trigger below refuse
            -- a line added to an entry of an EARLIER transaction (adding lines later would be an edit).
            CREATE OR REPLACE FUNCTION journal_entries_stamp_created_at() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                NEW.created_at := now();
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER journal_entries_stamp_created_at BEFORE INSERT ON journal_entries
                FOR EACH ROW EXECUTE FUNCTION journal_entries_stamp_created_at();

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
            CREATE TRIGGER journal_lines_same_transaction BEFORE INSERT ON journal_lines
                FOR EACH ROW EXECUTE FUNCTION journal_lines_same_transaction();

            -- Balance rule (RT-01): checked at COMMIT, so the app may insert the entry and its lines one by one.
            CREATE OR REPLACE FUNCTION ledger_assert_entry_balanced(p_entry uuid) RETURNS void
            LANGUAGE plpgsql AS $$
            DECLARE
                v_book text;
                v_lines bigint;
                v_debit numeric;
                v_credit numeric;
                v_other_book bigint;
            BEGIN
                SELECT book INTO v_book FROM journal_entries WHERE id = p_entry;

                SELECT count(*), coalesce(sum(l.debit_amount), 0), coalesce(sum(l.credit_amount), 0),
                       count(*) FILTER (WHERE a.book <> v_book)
                  INTO v_lines, v_debit, v_credit, v_other_book
                  FROM journal_lines l
                  JOIN ledger_accounts a ON a.id = l.account_id
                 WHERE l.entry_id = p_entry;

                IF v_lines < 2 THEN
                    RAISE EXCEPTION 'journal entry % has % line(s), at least 2 needed', p_entry, v_lines
                        USING ERRCODE = 'check_violation';
                END IF;
                IF v_debit <> v_credit THEN
                    RAISE EXCEPTION 'journal entry % is unbalanced: debit % <> credit %', p_entry, v_debit, v_credit
                        USING ERRCODE = 'check_violation';
                END IF;
                IF v_other_book > 0 THEN
                    RAISE EXCEPTION 'journal entry % (book %) has % line(s) on an account of another book', p_entry, v_book, v_other_book
                        USING ERRCODE = 'check_violation';
                END IF;
            END;
            $$;

            CREATE OR REPLACE FUNCTION journal_lines_check_balanced() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM ledger_assert_entry_balanced(NEW.entry_id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER journal_lines_balanced AFTER INSERT ON journal_lines
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION journal_lines_check_balanced();

            -- Also on the entry, so an entry with no lines at all is refused at commit.
            CREATE OR REPLACE FUNCTION journal_entries_check_balanced() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                PERFORM ledger_assert_entry_balanced(NEW.id);
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER journal_entries_balanced AFTER INSERT ON journal_entries
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION journal_entries_check_balanced();

            -- spec/02 ledger_balances: no account may go below zero on its normal side, except the doctor's
            -- available earnings (clawback, RT-02) and gateway clearing (refund before settlement).
            -- Same list as LedgerPoster::MAY_GO_NEGATIVE.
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
            CREATE TRIGGER ledger_balances_refuse_negative BEFORE INSERT OR UPDATE ON ledger_balances
                FOR EACH ROW EXECUTE FUNCTION ledger_balances_refuse_negative();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS ledger_balances;
            DROP TABLE IF EXISTS journal_lines;
            DROP TABLE IF EXISTS journal_entries;
            DROP TABLE IF EXISTS ledger_accounts;
            DROP FUNCTION IF EXISTS ledger_balances_refuse_negative();
            DROP FUNCTION IF EXISTS journal_entries_check_balanced();
            DROP FUNCTION IF EXISTS journal_lines_check_balanced();
            DROP FUNCTION IF EXISTS ledger_assert_entry_balanced(uuid);
            DROP FUNCTION IF EXISTS journal_lines_same_transaction();
            DROP FUNCTION IF EXISTS journal_entries_stamp_created_at();
            DROP FUNCTION IF EXISTS ledger_accounts_keep_identity();
            SQL);
    }
};
