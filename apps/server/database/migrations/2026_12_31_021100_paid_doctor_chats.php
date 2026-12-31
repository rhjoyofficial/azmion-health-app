<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * A chat with a fee (RT-47, plan-WP-21 point 17). It waits for its money until `pay_by`, and like an order at a partner it is born without
 * a basket: the ordinary checkout makes one, and the chat is given the one that bought it in the step to `waiting`, once. The checkout
 * confirms what was bought a moment before it closes the basket, so that the basket is really paid is asked when the transaction ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE doctor_chats ADD COLUMN pay_by timestamptz NULL;
            UPDATE doctor_chats SET pay_by = created_at WHERE fee_taka > 0;
            ALTER TABLE doctor_chats
                DROP CONSTRAINT doctor_chats_checkout_check,
                ADD CONSTRAINT doctor_chats_checkout_check CHECK (fee_taka <= 0 OR checkout_id IS NOT NULL OR status IN ('awaiting_payment','expired')),
                ADD CONSTRAINT doctor_chats_pay_by_check CHECK ((fee_taka = 0) = (pay_by IS NULL));
            -- Q: the job that ends the chats nobody paid.
            CREATE INDEX doctor_chats_pay_by_index ON doctor_chats (pay_by) WHERE status = 'awaiting_payment';
            CREATE UNIQUE INDEX checkouts_one_living_chat_unique ON checkouts (purpose_id)
                WHERE purpose_type = 'doctor_chat' AND status IN ('open','awaiting_payment','paid','free','partially_refunded');

            CREATE OR REPLACE FUNCTION doctor_chats_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                born text;
                is_bought boolean;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    born := CASE WHEN NEW.fee_taka > 0 THEN 'awaiting_payment' ELSE 'waiting' END;
                    -- An unknown status falls through to doctor_chats_status_check.
                    IF NEW.status IN ('awaiting_payment','waiting','assigned','answered','closed','expired') AND NEW.status <> born THEN
                        RAISE EXCEPTION 'doctor chat %: a chat with a fee is created awaiting_payment, a free one waiting, not %', NEW.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    IF NEW.checkout_id IS NOT NULL THEN
                        RAISE EXCEPTION 'doctor chat %: it gets its checkout when it is paid', NEW.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                is_bought := OLD.status = 'awaiting_payment' AND NEW.status = 'waiting';
                IF (NEW.person_id, NEW.origin, NEW.consult_id, NEW.fee_taka) IS DISTINCT FROM (OLD.person_id, OLD.origin, OLD.consult_id, OLD.fee_taka)
                   OR (NEW.checkout_id IS DISTINCT FROM OLD.checkout_id AND NOT (is_bought AND OLD.checkout_id IS NULL)) THEN
                    RAISE EXCEPTION 'doctor chat %: person, origin, consult, fee and checkout never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status AND (
                    OLD.status IN ('closed','expired')
                    OR NEW.status = 'awaiting_payment'
                    OR (OLD.status = 'awaiting_payment' AND NEW.status NOT IN ('waiting','expired'))) THEN
                    RAISE EXCEPTION 'doctor chat %: status may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;

                IF is_bought AND NEW.checkout_id IS NULL THEN
                    RAISE EXCEPTION 'doctor chat %: it has no checkout that paid it', OLD.id
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;

            CREATE OR REPLACE FUNCTION doctor_chats_paid_check() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                checkout_status text;
            BEGIN
                SELECT status INTO checkout_status FROM checkouts WHERE id = NEW.checkout_id;
                IF checkout_status IS DISTINCT FROM 'paid' AND checkout_status IS DISTINCT FROM 'free' THEN
                    RAISE EXCEPTION 'doctor chat %: checkout % is %, not paid', NEW.id, NEW.checkout_id, coalesce(checkout_status, 'missing')
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END;
            $$;
            CREATE CONSTRAINT TRIGGER doctor_chats_paid_check AFTER UPDATE ON doctor_chats
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (OLD.status = 'awaiting_payment' AND NEW.status = 'waiting')
                EXECUTE FUNCTION doctor_chats_paid_check();
            SQL);
    }

    public function down(): void
    {
        // The rule of before knows no chat with a fee and without a basket.
        if (DB::table('doctor_chats')->where('fee_taka', '>', 0)->whereNull('checkout_id')->exists()) {
            throw new RuntimeException('2026_12_31_021100 does not go back: a chat with a fee has no basket.');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER doctor_chats_paid_check ON doctor_chats;
            DROP FUNCTION doctor_chats_paid_check();
            DROP INDEX checkouts_one_living_chat_unique, doctor_chats_pay_by_index;
            ALTER TABLE doctor_chats
                DROP CONSTRAINT doctor_chats_pay_by_check,
                DROP CONSTRAINT doctor_chats_checkout_check,
                ADD CONSTRAINT doctor_chats_checkout_check CHECK (fee_taka = 0 OR checkout_id IS NOT NULL),
                DROP COLUMN pay_by;

            CREATE OR REPLACE FUNCTION doctor_chats_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                born text;
                checkout_status text;
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    born := CASE WHEN NEW.fee_taka > 0 THEN 'awaiting_payment' ELSE 'waiting' END;
                    -- An unknown status falls through to doctor_chats_status_check.
                    IF NEW.status IN ('awaiting_payment','waiting','assigned','answered','closed','expired') AND NEW.status <> born THEN
                        RAISE EXCEPTION 'doctor chat %: a chat with a fee is created awaiting_payment, a free one waiting, not %', NEW.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;

                IF (NEW.person_id, NEW.origin, NEW.consult_id, NEW.fee_taka, NEW.checkout_id)
                   IS DISTINCT FROM (OLD.person_id, OLD.origin, OLD.consult_id, OLD.fee_taka, OLD.checkout_id) THEN
                    RAISE EXCEPTION 'doctor chat %: person, origin, consult, fee and checkout never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF NEW.status IS DISTINCT FROM OLD.status AND (
                    OLD.status IN ('closed','expired')
                    OR NEW.status = 'awaiting_payment'
                    OR (OLD.status = 'awaiting_payment' AND NEW.status NOT IN ('waiting','expired'))) THEN
                    RAISE EXCEPTION 'doctor chat %: status may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;

                IF OLD.status = 'awaiting_payment' AND NEW.status = 'waiting' THEN
                    SELECT status INTO checkout_status FROM checkouts WHERE id = NEW.checkout_id;
                    IF checkout_status IS DISTINCT FROM 'paid' AND checkout_status IS DISTINCT FROM 'free' THEN
                        RAISE EXCEPTION 'doctor chat %: checkout % is %, not paid', OLD.id, NEW.checkout_id, coalesce(checkout_status, 'missing')
                            USING ERRCODE = 'check_violation';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }
};
