<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money out of a wallet, corrections of a wallet by hand, holds on the money of a doctor (plan-WP-13, 013020; decisions 28 to 30, 39, 40).
 *
 * - `wallet_payouts`: wallet money that leaves. With a `payment_id` it goes back to the card of that payment: a refund call to the bank, born
 *   agreed, never more than this payment gave to the wallet and has not got back. Without one it goes to an account in the name of the payer:
 *   asked for, agreed by two people about this very sum, paid by hand with a reference and not before `pay_after`. It stays `paid` when the
 *   bank sends it back later (`returned_at`). Name and number of the account may go when it has ended, the last digits stay.
 * - `wallet_adjustments`: goodwill or a mistake put right, with its reason. The entry in the books has no place for words, and the words
 *   about a payer must be able to go with their account.
 * - `payout_holds`: no money for this doctor until a person lifts it. Used from 13c on.
 * - `payout_items`: the account is copied when the batch is made, so that a later change cannot turn the payment round.
 */
return new class extends Migration
{
    private const string SUBJECT = 'num_nonnulls(payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id';

    private const string ONE_OPEN = 'kind, payment_id, refund_id, settlement_row_id, ledger_account_id, invoice_id';

    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(<<<'SQL'
            CREATE TABLE wallet_payouts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                amount_taka bigint NOT NULL,
                payment_id uuid NULL,
                status text NOT NULL,
                account_name text NULL,
                account_enc text NULL,
                account_last4 text NULL,
                pay_after timestamptz(6) NULL,
                reference text NULL,
                gateway_refund_no text NULL,
                gateway_refund_ref text NULL,
                sent_at timestamptz(6) NULL,
                next_check_at timestamptz(6) NULL,
                checks smallint NOT NULL DEFAULT 0,
                agreed_entry_id uuid NULL,
                end_entry_id uuid NULL,
                ended_at timestamptz(6) NULL,
                returned_at timestamptz(6) NULL,
                return_entry_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT wallet_payouts_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_payouts_payment_id_foreign FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_payouts_agreed_entry_id_foreign FOREIGN KEY (agreed_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_payouts_end_entry_id_foreign FOREIGN KEY (end_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_payouts_return_entry_id_foreign FOREIGN KEY (return_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_payouts_agreed_entry_id_unique UNIQUE (agreed_entry_id),
                CONSTRAINT wallet_payouts_end_entry_id_unique UNIQUE (end_entry_id),
                CONSTRAINT wallet_payouts_return_entry_id_unique UNIQUE (return_entry_id),
                CONSTRAINT wallet_payouts_gateway_refund_no_unique UNIQUE (gateway_refund_no),
                CONSTRAINT wallet_payouts_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT wallet_payouts_status_check CHECK (status IN ('requested','approved','initiated','paid','refused','failed')),
                CONSTRAINT wallet_payouts_checks_check CHECK (checks >= 0),
                CONSTRAINT wallet_payouts_way_check CHECK (
                    (payment_id IS NOT NULL AND num_nonnulls(account_name, account_enc, account_last4, pay_after, reference) = 0 AND status NOT IN ('requested','refused'))
                    OR (payment_id IS NULL AND account_last4 IS NOT NULL AND char_length(account_last4) = 4 AND pay_after IS NOT NULL
                        AND num_nonnulls(gateway_refund_no, gateway_refund_ref, sent_at, next_check_at) = 0 AND status <> 'initiated')),
                -- The money has left the wallet exactly when it was agreed, and what became of it is in the books when it has ended.
                CONSTRAINT wallet_payouts_agreed_check CHECK ((status IN ('approved','initiated','paid','failed')) = (agreed_entry_id IS NOT NULL)),
                CONSTRAINT wallet_payouts_end_check CHECK ((status IN ('paid','failed')) = (end_entry_id IS NOT NULL)
                    AND (status IN ('paid','failed','refused')) = (ended_at IS NOT NULL)),
                CONSTRAINT wallet_payouts_sent_check CHECK (coalesce(char_length(gateway_refund_no), 0) <= 30
                    AND (gateway_refund_no IS NULL) = (sent_at IS NULL) AND (status <> 'initiated' OR gateway_refund_no IS NOT NULL)
                    -- Also after two people said that it did not arrive: the bank is asked for some days more.
                    AND (next_check_at IS NULL OR status IN ('initiated','failed'))),
                CONSTRAINT wallet_payouts_paid_check CHECK (payment_id IS NOT NULL OR status <> 'paid'
                    OR (coalesce(char_length(btrim(reference)), 0) >= 3 AND ended_at >= pay_after)),
                CONSTRAINT wallet_payouts_returned_check CHECK ((returned_at IS NULL) = (return_entry_id IS NULL)
                    AND (returned_at IS NULL OR (status = 'paid' AND payment_id IS NULL)))
            );
            -- Q: the wallet page, what I asked for, newest first (also serves the foreign key).
            CREATE INDEX wallet_payouts_user_index ON wallet_payouts (user_id, created_at DESC, id DESC);
            -- One request for an account waits at a time: two taps are one request.
            CREATE UNIQUE INDEX wallet_payouts_one_open_account_unique ON wallet_payouts (user_id) WHERE payment_id IS NULL AND status IN ('requested','approved');
            CREATE INDEX wallet_payouts_payment_id_index ON wallet_payouts (payment_id) WHERE payment_id IS NOT NULL;
            -- Q: to send to a card now.
            CREATE INDEX wallet_payouts_to_send_index ON wallet_payouts (id) WHERE status = 'approved' AND payment_id IS NOT NULL;
            -- Q2: to ask the bank about.
            CREATE INDEX wallet_payouts_next_check_at_index ON wallet_payouts (next_check_at) WHERE next_check_at IS NOT NULL;
            -- Q: finance, what waits to be agreed or paid by hand, oldest first.
            CREATE INDEX wallet_payouts_by_hand_index ON wallet_payouts (created_at, id) WHERE payment_id IS NULL AND status IN ('requested','approved');
            -- Q: accounts of payouts that are long over, to wipe.
            CREATE INDEX wallet_payouts_account_to_wipe_index ON wallet_payouts (ended_at) WHERE account_enc IS NOT NULL AND ended_at IS NOT NULL;

            CREATE OR REPLACE FUNCTION wallet_payouts_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'wallet_payouts: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                       AND EXISTS (SELECT 1 FROM users u WHERE u.id = OLD.user_id AND u.is_sample)
                       AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.id = OLD.payment_id AND p.gateway <> 'practice') THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'wallet payout %: a row of money is never removed', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'INSERT' THEN
                    IF NEW.payment_id IS NOT NULL AND NEW.status <> 'approved' THEN
                        RAISE EXCEPTION 'a wallet payout to a card is created approved, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.payment_id IS NULL AND NEW.status <> 'requested' THEN
                        RAISE EXCEPTION 'a wallet payout to an account is created requested, not %', NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.payment_id IS NULL AND (NEW.account_name IS NULL OR NEW.account_enc IS NULL) THEN
                        RAISE EXCEPTION 'a wallet payout to an account is asked for with the whole account' USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.user_id, NEW.amount_taka, NEW.payment_id, NEW.account_last4, NEW.pay_after)
                   IS DISTINCT FROM (OLD.user_id, OLD.amount_taka, OLD.payment_id, OLD.account_last4, OLD.pay_after)
                   OR ((NEW.account_name, NEW.account_enc) IS DISTINCT FROM (OLD.account_name, OLD.account_enc)
                       AND (OLD.ended_at IS NULL OR NEW.account_enc IS NOT NULL OR NEW.account_name IS NOT NULL))
                   OR (OLD.gateway_refund_no IS NOT NULL AND (NEW.gateway_refund_no, NEW.sent_at) IS DISTINCT FROM (OLD.gateway_refund_no, OLD.sent_at))
                   OR (OLD.agreed_entry_id IS NOT NULL AND NEW.agreed_entry_id IS DISTINCT FROM OLD.agreed_entry_id)
                   OR (OLD.ended_at IS NOT NULL AND (NEW.end_entry_id, NEW.ended_at, NEW.reference) IS DISTINCT FROM (OLD.end_entry_id, OLD.ended_at, OLD.reference))
                   OR (OLD.returned_at IS NOT NULL AND (NEW.returned_at, NEW.return_entry_id) IS DISTINCT FROM (OLD.returned_at, OLD.return_entry_id)) THEN
                    RAISE EXCEPTION 'wallet payout %: login, sum, way, number and entries never change', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status THEN
                    IF NOT ((OLD.status = 'requested' AND NEW.status IN ('approved','refused'))
                        OR (OLD.payment_id IS NOT NULL AND OLD.status = 'approved' AND NEW.status = 'initiated')
                        OR (OLD.payment_id IS NULL AND OLD.status = 'approved' AND NEW.status IN ('paid','failed'))
                        OR (OLD.status = 'initiated' AND NEW.status IN ('paid','failed'))) THEN
                        RAISE EXCEPTION 'wallet payout % may not move from % to %', OLD.id, OLD.status, NEW.status USING ERRCODE = 'check_violation';
                    END IF;
                    IF OLD.status = 'requested' AND NEW.status = 'approved' AND NOT EXISTS (SELECT 1 FROM money_approvals a
                        WHERE a.kind = 'wallet_payout' AND a.subject_id = NEW.id AND a.status = 'approved' AND a.amount_taka = NEW.amount_taka
                          AND a.payload->>'what' = 'pay') THEN
                        RAISE EXCEPTION 'wallet payout % needs two people', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER wallet_payouts_guard BEFORE INSERT OR UPDATE OR DELETE ON wallet_payouts
                FOR EACH ROW EXECUTE FUNCTION wallet_payouts_guard();
            CREATE TRIGGER wallet_payouts_no_truncate BEFORE TRUNCATE ON wallet_payouts
                FOR EACH STATEMENT EXECUTE FUNCTION wallet_payouts_guard();

            CREATE OR REPLACE FUNCTION wallet_payouts_money_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_payer uuid;
                v_given bigint;
                v_back bigint;
            BEGIN
                -- A no-op UPDATE, not only a lock: a second payout to this card waits, and at REPEATABLE READ it gets a serialization
                -- error (repo CLAUDE.md).
                UPDATE payments SET updated_at = updated_at WHERE id = NEW.payment_id;
                SELECT c.payer_user_id INTO v_payer FROM payments p JOIN checkouts c ON c.id = p.checkout_id WHERE p.id = NEW.payment_id;
                IF NOT FOUND THEN
                    RETURN NULL; -- the payment FK reports it
                END IF;
                IF v_payer IS DISTINCT FROM NEW.user_id THEN
                    RAISE EXCEPTION 'wallet payout %: payment % was made by another login', NEW.id, NEW.payment_id USING ERRCODE = 'check_violation';
                END IF;
                SELECT coalesce(sum(from_payment_taka - cash_taka), 0) INTO v_given FROM refunds WHERE payment_id = NEW.payment_id AND status = 'succeeded';
                SELECT coalesce(sum(amount_taka), 0) INTO v_back FROM wallet_payouts WHERE payment_id = NEW.payment_id AND status <> 'failed';
                IF v_back > v_given THEN
                    RAISE EXCEPTION 'wallet payouts to payment % would give back % taka, more than the % taka it gave to the wallet', NEW.payment_id, v_back, v_given
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE TRIGGER wallet_payouts_money_guard AFTER INSERT ON wallet_payouts
                FOR EACH ROW WHEN (NEW.payment_id IS NOT NULL) EXECUTE FUNCTION wallet_payouts_money_guard();

            CREATE TABLE wallet_adjustments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                user_id uuid NOT NULL,
                direction text NOT NULL,
                amount_taka bigint NOT NULL,
                reason text NOT NULL,
                made_by uuid NOT NULL,
                agreed_by uuid NULL,
                entry_id uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT wallet_adjustments_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_adjustments_made_by_foreign FOREIGN KEY (made_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_adjustments_agreed_by_foreign FOREIGN KEY (agreed_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_adjustments_entry_id_foreign FOREIGN KEY (entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                CONSTRAINT wallet_adjustments_entry_id_unique UNIQUE (entry_id),
                CONSTRAINT wallet_adjustments_direction_check CHECK (direction IN ('up','down')),
                CONSTRAINT wallet_adjustments_amount_taka_check CHECK (amount_taka > 0),
                CONSTRAINT wallet_adjustments_reason_check CHECK (char_length(btrim(reason)) BETWEEN 10 AND 500)
            );
            -- Q: the adjustments of a login, newest first, and those of the last 24 hours (also serves the foreign key).
            CREATE INDEX wallet_adjustments_user_index ON wallet_adjustments (user_id, created_at DESC, id DESC);
            CREATE INDEX wallet_adjustments_made_by_index ON wallet_adjustments (made_by);
            CREATE INDEX wallet_adjustments_agreed_by_index ON wallet_adjustments (agreed_by) WHERE agreed_by IS NOT NULL;

            CREATE OR REPLACE FUNCTION wallet_adjustments_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'wallet_adjustments: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                       AND EXISTS (SELECT 1 FROM users u WHERE u.id = OLD.user_id AND u.is_sample) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'wallet adjustment %: a row of money is never removed', OLD.id USING ERRCODE = 'restrict_violation';
                END IF;
                IF TG_OP = 'UPDATE' THEN
                    IF to_jsonb(NEW) - ARRAY['reason','updated_at'] IS DISTINCT FROM to_jsonb(OLD) - ARRAY['reason','updated_at']
                       OR (NEW.reason <> OLD.reason AND NEW.reason <> '(erased text)') THEN
                        RAISE EXCEPTION 'wallet adjustment %: only its reason may go, nothing else changes', OLD.id USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- One person may have a staff login and a patient login on one phone.
                IF users_same_person(NEW.made_by, NEW.user_id) OR users_same_person(NEW.agreed_by, NEW.user_id)
                   OR users_same_person(NEW.made_by, NEW.agreed_by) THEN
                    RAISE EXCEPTION 'wallet adjustment %: asker, second person and the owner of the wallet are three people', NEW.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER wallet_adjustments_guard BEFORE INSERT OR UPDATE OR DELETE ON wallet_adjustments
                FOR EACH ROW EXECUTE FUNCTION wallet_adjustments_guard();
            CREATE TRIGGER wallet_adjustments_no_truncate BEFORE TRUNCATE ON wallet_adjustments
                FOR EACH STATEMENT EXECUTE FUNCTION wallet_adjustments_guard();

            CREATE TABLE payout_holds (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                doctor_id uuid NOT NULL,
                reason text NOT NULL,
                opened_at timestamptz(6) NOT NULL,
                opened_by uuid NULL,
                lifted_at timestamptz(6) NULL,
                lifted_by uuid NULL,
                lift_note text NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT payout_holds_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT payout_holds_opened_by_foreign FOREIGN KEY (opened_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT payout_holds_lifted_by_foreign FOREIGN KEY (lifted_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT payout_holds_reason_check CHECK (reason IN ('recovery_paired','by_hand')),
                CONSTRAINT payout_holds_opened_check CHECK (reason <> 'by_hand' OR opened_by IS NOT NULL),
                CONSTRAINT payout_holds_lifted_check CHECK (num_nonnulls(lifted_at, lifted_by, lift_note) = 0
                    OR (num_nonnulls(lifted_at, lifted_by, lift_note) = 3 AND char_length(btrim(lift_note)) >= 10))
            );
            CREATE UNIQUE INDEX payout_holds_one_open_unique ON payout_holds (doctor_id, reason) WHERE lifted_at IS NULL;
            CREATE INDEX payout_holds_doctor_index ON payout_holds (doctor_id, opened_at DESC);
            CREATE INDEX payout_holds_opened_by_index ON payout_holds (opened_by) WHERE opened_by IS NOT NULL;
            CREATE INDEX payout_holds_lifted_by_index ON payout_holds (lifted_by) WHERE lifted_by IS NOT NULL;

            CREATE OR REPLACE FUNCTION payout_holds_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM doctors d JOIN users u ON u.id = d.user_id WHERE d.id = OLD.doctor_id AND u.is_sample) THEN
                    RETURN OLD;
                END IF;
                IF TG_OP IN ('DELETE','TRUNCATE') THEN
                    RAISE EXCEPTION 'payout_holds: a hold is never removed, it is lifted' USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.lifted_at IS NOT NULL OR (NEW.doctor_id, NEW.reason, NEW.opened_at, NEW.opened_by)
                   IS DISTINCT FROM (OLD.doctor_id, OLD.reason, OLD.opened_at, OLD.opened_by) THEN
                    RAISE EXCEPTION 'payout hold %: a hold is only lifted, once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_holds_guard BEFORE UPDATE OR DELETE ON payout_holds
                FOR EACH ROW EXECUTE FUNCTION payout_holds_guard();
            CREATE TRIGGER payout_holds_no_truncate BEFORE TRUNCATE ON payout_holds
                FOR EACH STATEMENT EXECUTE FUNCTION payout_holds_guard();

            ALTER TABLE payout_items
                ADD COLUMN account_enc text NULL,
                ADD COLUMN account_last4 text NULL,
                ADD COLUMN returned_at timestamptz(6) NULL,
                ADD COLUMN return_entry_id uuid NULL,
                ADD CONSTRAINT payout_items_return_entry_id_foreign FOREIGN KEY (return_entry_id) REFERENCES journal_entries (id) ON DELETE RESTRICT,
                ADD CONSTRAINT payout_items_return_entry_id_unique UNIQUE (return_entry_id),
                ADD CONSTRAINT payout_items_account_check CHECK (account_enc IS NULL OR (account_last4 IS NOT NULL AND char_length(account_last4) = 4)),
                ADD CONSTRAINT payout_items_returned_check CHECK ((returned_at IS NULL) = (return_entry_id IS NULL) AND (returned_at IS NULL OR status = 'paid'));

            CREATE OR REPLACE FUNCTION payout_items_account_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.account_last4 IS DISTINCT FROM OLD.account_last4
                   OR (NEW.account_enc IS DISTINCT FROM OLD.account_enc AND (NEW.account_enc IS NOT NULL OR OLD.status = 'pending'))
                   OR (OLD.returned_at IS NOT NULL AND (NEW.returned_at, NEW.return_entry_id) IS DISTINCT FROM (OLD.returned_at, OLD.return_entry_id)) THEN
                    RAISE EXCEPTION 'payout item %: the account it is paid to never changes, and it comes back once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER payout_items_account_guard BEFORE UPDATE ON payout_items
                FOR EACH ROW EXECUTE FUNCTION payout_items_account_guard();

            -- One pass, one basket for its difference, whether it is paid at once or as a due.
            CREATE UNIQUE INDEX checkouts_one_living_difference_unique ON checkouts (purpose_id)
                WHERE purpose_type = 'fee_difference' AND status IN ('open','awaiting_payment','paid','free','partially_refunded');

            ALTER TABLE money_differences
                ADD COLUMN wallet_payout_id uuid NULL,
                ADD CONSTRAINT money_differences_wallet_payout_id_foreign FOREIGN KEY (wallet_payout_id) REFERENCES wallet_payouts (id) ON DELETE RESTRICT;
            CREATE INDEX money_differences_wallet_payout_id_index ON money_differences (wallet_payout_id) WHERE wallet_payout_id IS NOT NULL;
            SQL);
        $this->differencesNow(', wallet_payout_id');
    }

    public function down(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $words = '';
        foreach ([
            'payouts of wallet money' => 'SELECT count(*) FROM wallet_payouts',
            'wallets corrected by hand' => 'SELECT count(*) FROM wallet_adjustments',
            'holds on the money of a doctor' => 'SELECT count(*) FROM payout_holds',
            'payout items with their account' => 'SELECT count(*) FROM payout_items WHERE num_nonnulls(account_enc, account_last4, returned_at) > 0',
        ] as $what => $sql) {
            $count = (int) DB::scalar($sql);
            $words .= $count > 0 ? "{$count} {$what}; " : '';
        }
        if ($words !== '') {
            throw new RuntimeException("cannot go back: {$words}");
        }

        $this->differencesNow('');
        DB::unprepared(<<<'SQL'
            ALTER TABLE money_differences DROP COLUMN wallet_payout_id;
            DROP INDEX checkouts_one_living_difference_unique;
            DROP TRIGGER payout_items_account_guard ON payout_items;
            DROP FUNCTION payout_items_account_guard();
            ALTER TABLE payout_items DROP COLUMN account_enc, DROP COLUMN account_last4, DROP COLUMN returned_at, DROP COLUMN return_entry_id;
            DROP TABLE payout_holds;
            DROP FUNCTION payout_holds_guard();
            DROP TABLE wallet_adjustments;
            DROP FUNCTION wallet_adjustments_guard();
            DROP TABLE wallet_payouts;
            DROP FUNCTION wallet_payouts_guard();
            DROP FUNCTION wallet_payouts_money_guard();
            SQL);
    }

    /**
     * What a difference may be about, and that one thing has one open row.
     *
     * @param  literal-string  $more
     */
    private function differencesNow(string $more): void
    {
        DB::unprepared('ALTER TABLE money_differences DROP CONSTRAINT money_differences_subject_check, ADD CONSTRAINT money_differences_subject_check CHECK ('
            .self::SUBJECT.$more.') >= 1)');
        DB::unprepared('DROP INDEX money_differences_one_open_unique');
        DB::unprepared('CREATE UNIQUE INDEX money_differences_one_open_unique ON money_differences ('.self::ONE_OPEN.$more.") NULLS NOT DISTINCT WHERE status = 'open'");
    }
};
