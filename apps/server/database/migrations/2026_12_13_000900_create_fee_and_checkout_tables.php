<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M08 prices and baskets (spec/02 section 9; BR-08, FR-DOC-07, FR-PAY-01, 02, 08, 11, 12; RT-02, RT-29):
 * fee_schedules, checkouts, checkout_lines. Raw SQL: the safety lives in CHECKs and triggers.
 *
 * - fee_schedules: no two prices for the same thing at the same time (spec EXCLUDE, btree_gist); the range is
 *   [valid_from, valid_to), so back-to-back periods are allowed. Extra (plan LOW): valid_to > valid_from.
 * - checkouts: every spec CHECK, plus (plan R6):
 *   - a paid, partially refunded or refunded checkout has money_paid_taka = total_taka + wallet_used_taka;
 *     a free checkout has total_taka = 0;
 *   - checkouts_settle_check (DEFERRABLE INITIALLY DEFERRED constraint trigger): when a checkout becomes 'paid' or
 *     'free', at commit its gateway payments that are not late_after_hold sum to total_taka, the dues it paid
 *     (patient_dues.paid_checkout_id, status 'paid') sum to dues_added_taka and, for a booking checkout, the person
 *     has no open due left (spec Dues rule, CR-08). The patient_dues side re-checks the dues sum (migration 000910);
 *   - checkouts_paid_guard: once paid, the money columns and the basket identity are frozen, and the status only
 *     moves paid -> partially_refunded -> refunded (paid -> refunded allowed);
 *   - the R1 re-check on money_paid_taka / wallet_used_taka (checkouts_refund_cover_guard) needs the refunds table
 *     and lives in migration 000910.
 *   - Token CHECKs read a NULL snapshot as 0 (coalesce): spec/02's "token_discount_taka = 0 OR snapshot > 0" and
 *     "tokens_spent = discount x snapshot" are unknown, so accepted, when the snapshot is NULL. Extra: snapshot > 0.
 * - UNIQUE (id, purpose_id) and UNIQUE (id, person_id): targets of composite FKs (bookings.checkout_id by the lead
 *   in 001100; invoices and patient_dues in this group, plan decision 4 and R9).
 * - checkouts.purpose_id and checkout_lines.payee_id are polymorphic (no FK by design, plan decision 3);
 *   checkouts.loyalty_tier_id points at a WP-05 table: plain indexed uuid (plan decision 1).
 * - checkout_lines: extra CHECKs on the sign of each line kind (discounts and wallet <= 0, charges >= 0;
 *   'fee_difference' either way) and on the payee pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE fee_schedules (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                speciality_id uuid NOT NULL,
                booking_kind text NOT NULL,
                mode text NOT NULL,
                doctor_id uuid NULL,
                fee_taka bigint NOT NULL,
                platform_fee_bp integer NULL,
                valid_from timestamptz(6) NOT NULL,
                valid_to timestamptz(6) NULL,
                created_by uuid NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT fee_schedules_speciality_id_foreign FOREIGN KEY (speciality_id) REFERENCES specialities (id) ON DELETE RESTRICT,
                CONSTRAINT fee_schedules_doctor_id_foreign FOREIGN KEY (doctor_id) REFERENCES doctors (id) ON DELETE RESTRICT,
                CONSTRAINT fee_schedules_created_by_foreign FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT fee_schedules_booking_kind_check CHECK (booking_kind IN ('scheduled','instant','follow_up','report_followup')),
                CONSTRAINT fee_schedules_mode_check CHECK (mode IN ('video','audio')),
                CONSTRAINT fee_schedules_fee_taka_check CHECK (fee_taka >= 0),
                CONSTRAINT fee_schedules_platform_fee_bp_check CHECK (platform_fee_bp BETWEEN 0 AND 10000),
                CONSTRAINT fee_schedules_valid_range_check CHECK (valid_to IS NULL OR valid_to > valid_from),
                -- No two prices for the same thing at the same time (F6). A NULL doctor is the speciality price,
                -- compared as the nil uuid so two speciality prices also collide.
                CONSTRAINT fee_schedules_no_overlap EXCLUDE USING gist (
                    speciality_id WITH =,
                    booking_kind WITH =,
                    mode WITH =,
                    (coalesce(doctor_id, '00000000-0000-0000-0000-000000000000'::uuid)) WITH =,
                    tstzrange(valid_from, valid_to) WITH &&
                )
            );
            -- Q: fee lookup (also serves the speciality_id foreign key).
            CREATE INDEX fee_schedules_lookup_index ON fee_schedules (speciality_id, booking_kind, mode, valid_from DESC);
            CREATE INDEX fee_schedules_doctor_id_index ON fee_schedules (doctor_id) WHERE doctor_id IS NOT NULL;
            CREATE INDEX fee_schedules_created_by_index ON fee_schedules (created_by);

            CREATE TABLE checkouts (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                person_id uuid NOT NULL,
                payer_user_id uuid NOT NULL,
                purpose_type text NOT NULL,
                purpose_id uuid NOT NULL,
                subtotal_taka bigint NOT NULL,
                perk_discount_taka bigint NOT NULL DEFAULT 0,
                coupon_discount_taka bigint NOT NULL DEFAULT 0,
                token_discount_taka bigint NOT NULL DEFAULT 0,
                wallet_used_taka bigint NOT NULL DEFAULT 0,
                entitlement_discount_taka bigint NOT NULL DEFAULT 0,
                loyalty_discount_taka bigint NOT NULL DEFAULT 0,
                dues_added_taka bigint NOT NULL DEFAULT 0,
                tokens_spent bigint NOT NULL DEFAULT 0,
                tokens_per_taka_snapshot integer NULL,
                loyalty_tier_id uuid NULL,
                total_taka bigint NOT NULL,
                money_model text NOT NULL,
                discount_borne_by text NOT NULL,
                money_paid_taka bigint NOT NULL DEFAULT 0,
                refunded_taka bigint NOT NULL DEFAULT 0,
                status text NOT NULL,
                expires_at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT checkouts_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT checkouts_payer_user_id_foreign FOREIGN KEY (payer_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT checkouts_id_purpose_unique UNIQUE (id, purpose_id),
                CONSTRAINT checkouts_id_person_unique UNIQUE (id, person_id),
                CONSTRAINT checkouts_purpose_type_check CHECK (purpose_type IN
                    ('booking','doctor_chat','package','plan','service_order','wallet_topup','fee_difference')),
                CONSTRAINT checkouts_subtotal_taka_check CHECK (subtotal_taka >= 0),
                CONSTRAINT checkouts_perk_discount_taka_check CHECK (perk_discount_taka >= 0),
                CONSTRAINT checkouts_coupon_discount_taka_check CHECK (coupon_discount_taka >= 0),
                CONSTRAINT checkouts_token_discount_taka_check CHECK (token_discount_taka >= 0),
                CONSTRAINT checkouts_wallet_used_taka_check CHECK (wallet_used_taka >= 0),
                CONSTRAINT checkouts_entitlement_discount_taka_check CHECK (entitlement_discount_taka >= 0),
                CONSTRAINT checkouts_loyalty_discount_taka_check CHECK (loyalty_discount_taka >= 0),
                CONSTRAINT checkouts_dues_added_taka_check CHECK (dues_added_taka >= 0),
                -- Redeem rounds DOWN to whole taka: exactly the tokens needed are spent. No snapshot = no tokens.
                CONSTRAINT checkouts_tokens_spent_check CHECK (tokens_spent = token_discount_taka * coalesce(tokens_per_taka_snapshot, 0)),
                -- coalesce: as spec/02 words it, a NULL snapshot makes the CHECK unknown, which PostgreSQL accepts.
                CONSTRAINT checkouts_tokens_per_taka_check CHECK (token_discount_taka = 0 OR coalesce(tokens_per_taka_snapshot, 0) > 0),
                CONSTRAINT checkouts_tokens_per_taka_positive_check CHECK (tokens_per_taka_snapshot IS NULL OR tokens_per_taka_snapshot > 0),
                CONSTRAINT checkouts_total_taka_check CHECK (
                    total_taka = subtotal_taka + dues_added_taka - perk_discount_taka - coupon_discount_taka
                        - token_discount_taka - entitlement_discount_taka - loyalty_discount_taka - wallet_used_taka
                    AND total_taka >= 0),
                CONSTRAINT checkouts_money_model_check CHECK (money_model IN ('platform_collects','pass_through')),
                CONSTRAINT checkouts_discount_borne_by_check CHECK (discount_borne_by IN ('platform','shared')),
                CONSTRAINT checkouts_money_paid_taka_check CHECK (money_paid_taka >= 0),
                CONSTRAINT checkouts_refunded_taka_check CHECK (refunded_taka >= 0 AND refunded_taka <= money_paid_taka),
                CONSTRAINT checkouts_status_check CHECK (status IN
                    ('open','awaiting_payment','paid','free','expired','cancelled','refunded','partially_refunded')),
                -- Plan R6: a settled checkout was paid exactly (cash + wallet); a free one costs nothing.
                CONSTRAINT checkouts_paid_amount_check CHECK (
                    status NOT IN ('paid','refunded','partially_refunded') OR money_paid_taka = total_taka + wallet_used_taka),
                CONSTRAINT checkouts_free_total_check CHECK (status <> 'free' OR total_taka = 0)
            );
            -- Q: checkout of this booking.
            CREATE INDEX checkouts_purpose_index ON checkouts (purpose_type, purpose_id);
            -- Q: a person's checkouts (also serves the person_id foreign key).
            CREATE INDEX checkouts_person_index ON checkouts (person_id, created_at DESC);
            CREATE INDEX checkouts_payer_user_id_index ON checkouts (payer_user_id);
            CREATE INDEX checkouts_loyalty_tier_id_index ON checkouts (loyalty_tier_id) WHERE loyalty_tier_id IS NOT NULL;

            CREATE TABLE checkout_lines (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                checkout_id uuid NOT NULL,
                kind text NOT NULL,
                description text NOT NULL,
                amount_taka bigint NOT NULL,
                vat_class text NOT NULL,
                payee_type text NULL,
                payee_id uuid NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT checkout_lines_checkout_id_foreign FOREIGN KEY (checkout_id) REFERENCES checkouts (id) ON DELETE CASCADE,
                CONSTRAINT checkout_lines_kind_check CHECK (kind IN ('doctor_service','platform_fee','service_item','package','plan',
                    'perk_discount','coupon_discount','token_discount','entitlement','wallet','loyalty_discount','due','fee_difference')),
                CONSTRAINT checkout_lines_vat_class_check CHECK (vat_class IN ('exempt','taxable','none')),
                CONSTRAINT checkout_lines_payee_type_check CHECK (payee_type IN ('doctor','partner','platform')),
                -- Positive charge, negative discount (spec); a fee difference can go either way.
                CONSTRAINT checkout_lines_discount_sign_check CHECK (
                    kind NOT IN ('perk_discount','coupon_discount','token_discount','entitlement','wallet','loyalty_discount')
                    OR amount_taka <= 0),
                CONSTRAINT checkout_lines_charge_sign_check CHECK (
                    kind NOT IN ('doctor_service','platform_fee','service_item','package','plan','due') OR amount_taka >= 0),
                CONSTRAINT checkout_lines_payee_pair_check CHECK (
                    (payee_id IS NULL OR payee_type IS NOT NULL) AND (payee_type NOT IN ('doctor','partner') OR payee_id IS NOT NULL))
            );
            CREATE INDEX checkout_lines_checkout_id_index ON checkout_lines (checkout_id);

            -- Plan R6: once paid, the basket and its money are history. Refunds are new rows elsewhere and move only
            -- refunded_taka and the status (paid -> partially_refunded -> refunded).
            CREATE OR REPLACE FUNCTION checkouts_paid_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                -- Verifier round 1: the refund statuses are reached only from paid, so the settle check (which runs
                -- when a checkout becomes paid or free) can never be skipped.
                IF TG_OP = 'INSERT' THEN
                    IF NEW.status IN ('partially_refunded','refunded') THEN
                        RAISE EXCEPTION 'checkout % is created %: a checkout reaches the refund statuses only from paid', NEW.id, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                -- A free checkout is settled at zero and final: nothing changes after (security review of round 1).
                IF OLD.status = 'free' THEN
                    IF ROW(NEW.*) IS DISTINCT FROM ROW(OLD.*) AND (NEW.status IS DISTINCT FROM OLD.status
                       OR (NEW.subtotal_taka, NEW.total_taka, NEW.money_paid_taka, NEW.wallet_used_taka, NEW.dues_added_taka,
                           NEW.person_id, NEW.purpose_type, NEW.purpose_id)
                          IS DISTINCT FROM (OLD.subtotal_taka, OLD.total_taka, OLD.money_paid_taka, OLD.wallet_used_taka,
                           OLD.dues_added_taka, OLD.person_id, OLD.purpose_type, OLD.purpose_id)) THEN
                        RAISE EXCEPTION 'checkout % is free: it is final, its status, basket and money never change', OLD.id
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF OLD.status NOT IN ('paid','partially_refunded','refunded') THEN
                    IF NEW.status IN ('partially_refunded','refunded') THEN
                        RAISE EXCEPTION 'checkout % is %: its status may not move to %', OLD.id, OLD.status, NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'paid' AND NEW.status IN ('partially_refunded','refunded'))
                    OR (OLD.status = 'partially_refunded' AND NEW.status = 'refunded')) THEN
                    RAISE EXCEPTION 'checkout % is %: its status may not move to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                IF (NEW.person_id, NEW.payer_user_id, NEW.purpose_type, NEW.purpose_id, NEW.subtotal_taka,
                    NEW.perk_discount_taka, NEW.coupon_discount_taka, NEW.token_discount_taka, NEW.wallet_used_taka,
                    NEW.entitlement_discount_taka, NEW.loyalty_discount_taka, NEW.dues_added_taka, NEW.tokens_spent,
                    NEW.tokens_per_taka_snapshot, NEW.loyalty_tier_id, NEW.total_taka, NEW.money_model,
                    NEW.discount_borne_by, NEW.money_paid_taka)
                   IS DISTINCT FROM
                   (OLD.person_id, OLD.payer_user_id, OLD.purpose_type, OLD.purpose_id, OLD.subtotal_taka,
                    OLD.perk_discount_taka, OLD.coupon_discount_taka, OLD.token_discount_taka, OLD.wallet_used_taka,
                    OLD.entitlement_discount_taka, OLD.loyalty_discount_taka, OLD.dues_added_taka, OLD.tokens_spent,
                    OLD.tokens_per_taka_snapshot, OLD.loyalty_tier_id, OLD.total_taka, OLD.money_model,
                    OLD.discount_borne_by, OLD.money_paid_taka) THEN
                    RAISE EXCEPTION 'checkout % is %: its basket and money paid are frozen', OLD.id, OLD.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            CREATE TRIGGER checkouts_paid_guard BEFORE INSERT OR UPDATE ON checkouts
                FOR EACH ROW EXECUTE FUNCTION checkouts_paid_guard();

            -- The dues half of the settle check, shared with the patient_dues trigger (migration 000910).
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
            CREATE CONSTRAINT TRIGGER checkouts_settle_check_insert AFTER INSERT ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.status IN ('paid','free','partially_refunded','refunded'))
                EXECUTE FUNCTION checkouts_settle_check();
            CREATE CONSTRAINT TRIGGER checkouts_settle_check AFTER UPDATE OF status ON checkouts
                DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW
                WHEN (NEW.status IN ('paid','free','partially_refunded','refunded')
                      AND OLD.status IS DISTINCT FROM NEW.status
                      AND NOT (OLD.status IN ('paid','partially_refunded','refunded')
                               AND NEW.status IN ('paid','partially_refunded','refunded')))
                EXECUTE FUNCTION checkouts_settle_check();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS checkout_lines;
            DROP TABLE IF EXISTS checkouts;
            DROP TABLE IF EXISTS fee_schedules;
            DROP FUNCTION IF EXISTS checkouts_settle_check();
            DROP FUNCTION IF EXISTS checkouts_assert_dues_paid(uuid);
            DROP FUNCTION IF EXISTS checkouts_paid_guard();
            SQL);
    }
};
