<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Two doors in the guards of the money tables (plan-WP-13 decision 48, and the sample data), and a place for the words of whoever decided
 * about a held payment. Everything else stays as it was.
 *
 * 1. Words of the office about a payer go with the account of the payer. On a request for a second person that is over, `reason` may
 *    become the fixed text below, and nothing else may change with it. Only where a payer is named: why the office asked for another
 *    limit (setting_value) is evidence about the office and stays.
 *
 * 2. The reset of sample data (the flag of 2026_12_22_011000 and 2026_12_24_012000) may delete money rows of a sample PERSON. A payment,
 *    its diary and a refund only when the money never came from the real bank: every payment of the basket is one of the practice bank.
 *    The doors look at the parents, so whoever resets deletes the children first; a row without a parent stays. No row changes by this
 *    door, no table is emptied, and the books have no door at all: a reset reverses their entries.
 *
 * 3. `payments.hold_note`: why a person of the office let a held payment through or sent it back. Until now only the audit log had these
 *    words, and nothing takes them out of there. Written once; after that they can only go.
 */
return new class extends Migration
{
    /** MoneySection::ERASED_REASON says the same: the table wants ten letters or more. */
    private const string ERASED = '(erased text)';

    public function up(): void
    {
        $sample = "TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'";
        $basket = "EXISTS (SELECT 1 FROM checkouts c JOIN persons p ON p.id = c.person_id WHERE c.id = OLD.checkout_id AND p.is_sample)
                       AND NOT EXISTS (SELECT 1 FROM payments o WHERE o.checkout_id = OLD.checkout_id AND o.gateway <> 'practice')";
        $erased = self::ERASED;

        DB::unprepared(self::guards(
            payments: self::door($sample, "OLD.gateway = 'practice' AND {$basket}"),
            refunds: self::door($sample, $basket),
            dues: self::door($sample, 'EXISTS (SELECT 1 FROM persons p WHERE p.id = OLD.person_id AND p.is_sample)'),
            earnings: self::door($sample, 'EXISTS (SELECT 1 FROM bookings b JOIN persons p ON p.id = b.person_id WHERE b.id = OLD.booking_id AND p.is_sample)'),
            approvals: self::door($sample, 'EXISTS (SELECT 1 FROM users u WHERE u.id = OLD.beneficiary_user_id AND u.is_sample)').<<<SQL

                IF TG_OP = 'UPDATE' AND OLD.status <> 'pending' AND OLD.beneficiary_user_id IS NOT NULL AND NEW.reason = '{$erased}'
                   AND to_jsonb(NEW) - ARRAY['reason','updated_at'] IS NOT DISTINCT FROM to_jsonb(OLD) - ARRAY['reason','updated_at'] THEN
                    RETURN NEW;
                END IF;
SQL,
        ));
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION payment_events_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF {$sample} AND EXISTS (SELECT 1 FROM payments y JOIN checkouts c ON c.id = y.checkout_id JOIN persons p ON p.id = c.person_id
                    WHERE y.id = OLD.payment_id AND y.gateway = 'practice' AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            \$\$;
            DROP TRIGGER payment_events_append_only ON payment_events;
            CREATE TRIGGER payment_events_append_only BEFORE UPDATE OR DELETE ON payment_events
                FOR EACH ROW EXECUTE FUNCTION payment_events_guard();
            ALTER TABLE payments ADD COLUMN hold_note text NULL,
                ADD CONSTRAINT payments_hold_note_check CHECK (char_length(btrim(hold_note)) BETWEEN 10 AND 500);
            CREATE OR REPLACE FUNCTION payments_hold_note_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF OLD.hold_note IS NOT NULL AND NEW.hold_note IS NOT NULL AND NEW.hold_note <> OLD.hold_note THEN
                    RAISE EXCEPTION 'payment %: why it was decided is written once', OLD.id USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER payments_hold_note_guard BEFORE UPDATE OF hold_note ON payments
                FOR EACH ROW EXECUTE FUNCTION payments_hold_note_guard();
            SQL);
    }

    /** The guards of 000910, 013005, 013010 and 013015 again, word for word. Not over words that stand nowhere else. */
    public function down(): void
    {
        $words = DB::table('payments')->whereNotNull('hold_note')->count();
        if ($words > 0) {
            throw new RuntimeException("cannot go back: {$words} payments with the words of whoever decided");
        }
        DB::unprepared(self::guards());
        DB::unprepared(<<<'SQL'
            DROP TRIGGER payment_events_append_only ON payment_events;
            CREATE TRIGGER payment_events_append_only BEFORE UPDATE OR DELETE ON payment_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION payment_events_guard();
            DROP TRIGGER payments_hold_note_guard ON payments;
            DROP FUNCTION payments_hold_note_guard();
            ALTER TABLE payments DROP COLUMN hold_note;
            SQL);
    }

    /**
     * @param  literal-string  $sample  the reset of sample data is running, and a row is deleted
     * @param  literal-string  $condition  the row belongs to it
     * @return literal-string
     */
    private static function door(string $sample, string $condition): string
    {
        return "\n                IF {$sample} AND {$condition} THEN\n                    RETURN OLD;\n                END IF;";
    }

    /**
     * The five functions as they were built, each with its door, or with none.
     *
     * @param  literal-string  $payments
     * @param  literal-string  $refunds
     * @param  literal-string  $dues
     * @param  literal-string  $earnings
     * @param  literal-string  $approvals
     * @return literal-string
     */
    private static function guards(string $payments = '', string $refunds = '', string $dues = '', string $earnings = '', string $approvals = ''): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION payments_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'payments: TRUNCATE refused (gateway records of money)' USING ERRCODE = 'restrict_violation';
                END IF;{$payments}
                IF OLD.status IN ('on_hold','closed','paid','partially_refunded','refunded') THEN
                    RAISE EXCEPTION 'payment % is %: it received money and is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            \$\$;

            CREATE OR REPLACE FUNCTION refunds_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'refunds: TRUNCATE refused (a refund that moved money is never removed)'
                        USING ERRCODE = 'restrict_violation';
                END IF;{$refunds}
                IF OLD.status IN ('initiated','succeeded') THEN
                    RAISE EXCEPTION 'refund % is %: it moved money and is never deleted', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN OLD;
            END;
            \$\$;

            CREATE OR REPLACE FUNCTION patient_dues_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'patient_dues: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;{$dues}
                RAISE EXCEPTION 'due % is %: a due is never deleted (an open due is waived)', OLD.id, OLD.status
                    USING ERRCODE = 'restrict_violation';
            END;
            \$\$;

            CREATE OR REPLACE FUNCTION doctor_earnings_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN{$earnings}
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
            \$\$;

            CREATE OR REPLACE FUNCTION money_approvals_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN{$approvals}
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
            \$\$;
            SQL;
    }
};
