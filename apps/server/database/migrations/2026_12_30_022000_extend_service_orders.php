<?php

declare(strict_types=1);

use App\Core\Database\RowVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Orders at partner labs and pharmacies (plan-WP-22 "Database first", 22a).
 *
 * - `priced_at` fixes the price: total and lines stand still from then on. The trigger on the lines WRITES the order row, so a price
 *   that is fixed at the same moment is seen at both isolation levels.
 * - `sent_at` is the border of the partner: it sees no order without it. A lab order gets it only when it is paid (or costs nothing),
 *   a medicine order at once, because the pharmacy has to name the price.
 * - `checkout_id` is set when the basket is good, together with our share and the partner's money. Both stand still afterwards.
 * - A paid order cannot end without a word about the money: refund_bp (0 to 10000) is written in the transaction that ends it, and a
 *   job sends it (`refund_settled_at`).
 * - `prescription_item_id`: a medicine line answers one line of the prescription, also one that the doctor typed by hand. A line of the
 *   prescription without an answer in a priced order means "do not have it".
 * - The number comes from a sequence and not from a counter row, as for bookings and prescriptions: nobody waits for anybody.
 * - A partner login that was taken away may come back: one living row for a login, instead of one row for ever for a pair.
 * - Our share of every order (`services.commission_bp`) changes only when a second person agrees, as the limit of the second person does.
 * - Two people may have the same partner open: every write to `partners` moves its version, and an old page is refused.
 * - An upload of a lab hangs on its order AND on the person of that order (composite foreign key), as the vault item already does.
 */
return new class extends Migration
{
    private const string OLD_REFUND_REASONS = "'doctor_no_show','patient_cancel','reschedule_rule','call_not_enough','fee_difference',
        'instant_queue_timeout','hold_expired_paid','consent_refused','unable_to_complete','complaint','admin','doctor_unavailable',
        'queue_left','office_cancel','patient_no_show','call_not_started','paid_twice','held_refused','basket_changed'";

    private const string NEW_REFUND_REASONS = "'partner_declined','partner_silent','order_cancelled','prescription_stopped'";

    public function up(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::unprepared(self::ORDERS);
        DB::unprepared(self::LINES);
        DB::unprepared(self::PARTNERS_AND_REPORTS);
        $this->refundReasons(self::OLD_REFUND_REASONS.','.self::NEW_REFUND_REASONS);
        $this->secondPersonFor("'money.two_person_threshold_taka','tokens.per_taka','tokens.max_earn_bp','invite.reward_tokens','invite.reward_tokens_new_user','services.commission_bp'");
        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX checkouts_one_living_sale_unique ON checkouts (purpose_type, purpose_id)
                WHERE purpose_type IN ('service_order','package','plan') AND status IN ('open','awaiting_payment','paid','free','partially_refunded');
            SQL);
        RowVersion::guard('partners');
    }

    private const string ORDERS = <<<'SQL'
        CREATE SEQUENCE service_order_number_seq AS bigint MINVALUE 1 START 1 NO CYCLE;
        ALTER SEQUENCE service_order_number_seq OWNED BY service_orders.number;

        ALTER TABLE service_orders
            ADD COLUMN priced_at timestamptz(6) NULL,
            ADD COLUMN sent_at timestamptz(6) NULL,
            ADD COLUMN pay_by timestamptz(6) NULL,
            ADD COLUMN upazila_id uuid NULL,
            ADD COLUMN wanted_from timestamptz(6) NULL,
            ADD COLUMN wanted_to timestamptz(6) NULL,
            ADD COLUMN step text NULL,
            ADD COLUMN commission_bp integer NULL,
            ADD COLUMN partner_share_taka bigint NOT NULL DEFAULT 0,
            ADD COLUMN partner_back_taka bigint NOT NULL DEFAULT 0,
            ADD COLUMN refund_bp integer NULL,
            ADD COLUMN refund_reason text NULL,
            ADD COLUMN refund_decided_at timestamptz(6) NULL,
            ADD COLUMN refund_settled_at timestamptz(6) NULL,
            ADD COLUMN visitor_name_enc text NULL,
            ADD COLUMN visitor_phone_enc text NULL,
            ADD COLUMN contact_hidden_at timestamptz(6) NULL,
            ADD CONSTRAINT service_orders_upazila_id_foreign FOREIGN KEY (upazila_id) REFERENCES areas (id) ON DELETE RESTRICT,
            ADD CONSTRAINT service_orders_window_check CHECK (num_nulls(wanted_from, wanted_to) IN (0, 2) AND (wanted_from IS NULL OR wanted_to > wanted_from)),
            ADD CONSTRAINT service_orders_priced_check CHECK (checkout_id IS NULL OR priced_at IS NOT NULL),
            ADD CONSTRAINT service_orders_sent_check CHECK (sent_at IS NULL OR kind = 'medicine'
                OR (priced_at IS NOT NULL AND (total_taka = 0 OR checkout_id IS NOT NULL))),
            ADD CONSTRAINT service_orders_seen_check CHECK (status NOT IN ('accepted','scheduled','in_progress','completed','rejected') OR sent_at IS NOT NULL),
            ADD CONSTRAINT service_orders_paid_before_yes_check CHECK (status NOT IN ('accepted','scheduled','in_progress','completed')
                OR (priced_at IS NOT NULL AND (total_taka = 0 OR checkout_id IS NOT NULL))),
            ADD CONSTRAINT service_orders_step_check CHECK (step IS NULL OR (status IN ('in_progress','completed','cancelled') AND CASE kind
                WHEN 'lab_home_collection' THEN step IN ('on_the_way','sample_taken')
                WHEN 'lab_walk_in' THEN step = 'sample_taken'
                WHEN 'medicine' THEN step IN ('packed','on_the_way')
                WHEN 'clinic_visit' THEN step = 'visit_begun'
                ELSE step IN ('on_the_way','visit_begun') END)),
            ADD CONSTRAINT service_orders_partner_money_check CHECK (
                (commission_bp IS NULL OR (commission_bp BETWEEN 0 AND 10000 AND checkout_id IS NOT NULL))
                AND partner_share_taka >= 0 AND partner_share_taka <= greatest(total_taka, 0) AND (partner_share_taka = 0 OR commission_bp IS NOT NULL)
                AND partner_back_taka >= 0 AND partner_back_taka <= partner_share_taka),
            ADD CONSTRAINT service_orders_refund_check CHECK (
                num_nulls(refund_bp, refund_reason, refund_decided_at) IN (0, 3)
                AND (refund_settled_at IS NULL OR refund_bp IS NOT NULL)
                AND (refund_bp IS NULL OR refund_bp BETWEEN 0 AND 10000)
                AND (refund_reason IS NULL OR refund_reason IN ('partner_declined','partner_silent','order_cancelled','prescription_stopped'))
                AND (refund_bp IS NOT NULL) = (checkout_id IS NOT NULL AND status IN ('cancelled','rejected')));

        CREATE TRIGGER service_orders_area_level_guard BEFORE INSERT OR UPDATE OF upazila_id ON service_orders
            FOR EACH ROW EXECUTE FUNCTION core_area_level_guard('upazila_id', 'upazila');

        CREATE UNIQUE INDEX service_orders_one_living_medicine_unique ON service_orders (prescription_version_id)
            WHERE kind = 'medicine' AND status IN ('requested','accepted','scheduled','in_progress');
        -- Q: the page of a partner, own and sent orders only.
        DROP INDEX service_orders_partner_queue_index;
        CREATE INDEX service_orders_partner_queue_index ON service_orders (partner_id, status, sent_at DESC, id DESC) WHERE sent_at IS NOT NULL;
        -- Serves the partner_id foreign key for orders that were never sent.
        CREATE INDEX service_orders_partner_id_index ON service_orders (partner_id);
        CREATE INDEX service_orders_upazila_id_index ON service_orders (upazila_id) WHERE upazila_id IS NOT NULL;
        -- Q: the office follows orders, newest first.
        CREATE INDEX service_orders_created_index ON service_orders (created_at DESC, id DESC);
        -- Q: orders whose time to pay is over.
        CREATE INDEX service_orders_pay_by_index ON service_orders (pay_by) WHERE status = 'requested' AND checkout_id IS NULL AND pay_by IS NOT NULL;
        -- Q: partners who have not answered.
        CREATE INDEX service_orders_waiting_index ON service_orders (sent_at) WHERE status = 'requested' AND sent_at IS NOT NULL;
        -- Q: money that is decided and not sent.
        CREATE INDEX service_orders_refund_open_index ON service_orders (refund_decided_at) WHERE refund_bp IS NOT NULL AND refund_settled_at IS NULL;

        CREATE OR REPLACE FUNCTION service_orders_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_steps constant text[] := ARRAY['packed','on_the_way','sample_taken','visit_begun'];
        BEGIN
            IF TG_OP = 'INSERT' THEN
                -- An unknown status falls through to service_orders_status_check.
                IF NEW.status IN ('accepted','scheduled','in_progress','completed','cancelled','rejected') THEN
                    RAISE EXCEPTION 'a service order is created requested, not %: every later status goes through the status machine', NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END IF;
            IF (NEW.number, NEW.kind, NEW.person_id, NEW.ordered_by, NEW.partner_id)
               IS DISTINCT FROM (OLD.number, OLD.kind, OLD.person_id, OLD.ordered_by, OLD.partner_id) THEN
                RAISE EXCEPTION 'service order %: number, kind, person, orderer and partner never change', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END IF;
            IF (NEW.prescription_version_id, NEW.consent_record_id) IS DISTINCT FROM (OLD.prescription_version_id, OLD.consent_record_id) THEN
                RAISE EXCEPTION 'service order %: prescription and consent never change', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.checkout_id IS NOT NULL AND NEW.checkout_id IS DISTINCT FROM OLD.checkout_id THEN
                RAISE EXCEPTION 'service order %: its checkout is set once and never changes', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.checkout_id IS NOT NULL AND (NEW.commission_bp, NEW.partner_share_taka) IS DISTINCT FROM (OLD.commission_bp, OLD.partner_share_taka) THEN
                RAISE EXCEPTION 'service order %: the money of the partner is fixed with the payment', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF NEW.partner_back_taka < OLD.partner_back_taka THEN
                RAISE EXCEPTION 'service order %: what went back only grows', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF (OLD.sent_at IS NOT NULL AND NEW.sent_at IS DISTINCT FROM OLD.sent_at)
               OR (OLD.refund_settled_at IS NOT NULL AND NEW.refund_settled_at IS DISTINCT FROM OLD.refund_settled_at) THEN
                RAISE EXCEPTION 'service order %: the time it was sent and the time its money went back is set once', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.refund_decided_at IS NOT NULL AND (NEW.refund_bp, NEW.refund_reason, NEW.refund_decided_at)
               IS DISTINCT FROM (OLD.refund_bp, OLD.refund_reason, OLD.refund_decided_at) THEN
                RAISE EXCEPTION 'service order %: what goes back is decided once', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.step IS NOT NULL AND (NEW.step IS NULL OR array_position(v_steps, NEW.step) < array_position(v_steps, OLD.step)) THEN
                RAISE EXCEPTION 'service order %: steps only go forward', OLD.id USING ERRCODE = 'check_violation';
            END IF;
            IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                (OLD.status = 'requested' AND NEW.status IN ('accepted','rejected','cancelled'))
                OR (OLD.status = 'accepted' AND NEW.status IN ('scheduled','in_progress','cancelled'))
                OR (OLD.status = 'scheduled' AND NEW.status IN ('in_progress','cancelled'))
                -- A spoiled sample, a parcel that comes back: only the office does this.
                OR (OLD.status = 'in_progress' AND NEW.status IN ('completed','cancelled'))) THEN
                RAISE EXCEPTION 'service order % may not move from % to %', OLD.id, OLD.status, NEW.status
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;

        CREATE OR REPLACE FUNCTION service_order_price_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_lines bigint;
        BEGIN
            IF OLD.priced_at IS NOT NULL AND (NEW.priced_at, NEW.total_taka) IS DISTINCT FROM (OLD.priced_at, OLD.total_taka) THEN
                RAISE EXCEPTION 'service order %: its price is fixed', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            IF OLD.priced_at IS NULL AND NEW.priced_at IS NOT NULL THEN
                SELECT coalesce(sum(line_total_taka), 0) INTO v_lines FROM service_order_items WHERE order_id = NEW.id;
                IF v_lines <> NEW.total_taka THEN
                    RAISE EXCEPTION 'service order %: its lines make % taka, its total says %', NEW.id, v_lines, NEW.total_taka
                        USING ERRCODE = 'check_violation';
                END IF;
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER service_order_price_guard BEFORE UPDATE ON service_orders
            FOR EACH ROW EXECUTE FUNCTION service_order_price_guard();

        CREATE OR REPLACE FUNCTION service_order_born_unpriced() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            RAISE EXCEPTION 'service order %: its price is fixed after its lines are written', NEW.id USING ERRCODE = 'check_violation';
        END;
        $$;
        CREATE TRIGGER service_order_born_unpriced BEFORE INSERT ON service_orders
            FOR EACH ROW WHEN (NEW.priced_at IS NOT NULL) EXECUTE FUNCTION service_order_born_unpriced();

        ALTER TABLE service_order_events
            ADD COLUMN step text NULL,
            ADD CONSTRAINT service_order_events_step_check CHECK (step IN ('packed','on_the_way','sample_taken','visit_begun'));
        SQL;

    private const string LINES = <<<'SQL'
        ALTER TABLE service_order_items
            ADD COLUMN prescription_item_id uuid NULL,
            ADD CONSTRAINT service_order_items_prescription_item_id_foreign FOREIGN KEY (prescription_item_id)
                REFERENCES prescription_items (id) ON DELETE RESTRICT,
            DROP CONSTRAINT service_order_items_one_thing_check,
            ADD CONSTRAINT service_order_items_one_thing_check CHECK (
                (partner_service_id IS NOT NULL) <> (medicine_id IS NOT NULL OR prescription_item_id IS NOT NULL)
                -- The account was deleted: what it was is gone, what it cost stays.
                OR (name_snapshot = '(erased text)' AND num_nonnulls(partner_service_id, medicine_id, prescription_item_id) = 0));
        -- One line for one service and for one medicine of the paper: more of it is the quantity.
        CREATE UNIQUE INDEX service_order_items_service_unique ON service_order_items (order_id, partner_service_id) WHERE partner_service_id IS NOT NULL;
        CREATE UNIQUE INDEX service_order_items_prescription_item_unique ON service_order_items (order_id, prescription_item_id) WHERE prescription_item_id IS NOT NULL;
        CREATE INDEX service_order_items_prescription_item_id_index ON service_order_items (prescription_item_id) WHERE prescription_item_id IS NOT NULL;

        CREATE OR REPLACE FUNCTION service_order_items_frozen() RETURNS trigger
        LANGUAGE plpgsql AS $$
        DECLARE
            v_order uuid := CASE WHEN TG_OP = 'DELETE' THEN OLD.order_id ELSE NEW.order_id END;
            v_priced timestamptz;
            v_status text;
        BEGIN
            -- Written, not only locked: a price that is fixed at the same moment is seen (repo CLAUDE.md).
            UPDATE service_orders SET updated_at = updated_at WHERE id = v_order RETURNING priced_at, status INTO v_priced, v_status;
            -- A deletion takes the words of an order that is over, whole, and leaves every number.
            IF TG_OP = 'UPDATE' AND v_status IN ('completed','cancelled','rejected') AND NEW.name_snapshot = '(erased text)'
               AND num_nonnulls(NEW.partner_service_id, NEW.medicine_id, NEW.prescription_item_id) = 0
               AND (NEW.id, NEW.order_id, NEW.quantity, NEW.unit_price_taka, NEW.line_total_taka)
                   IS NOT DISTINCT FROM (OLD.id, OLD.order_id, OLD.quantity, OLD.unit_price_taka, OLD.line_total_taka) THEN
                RETURN NEW;
            END IF;
            IF v_priced IS NOT NULL THEN
                RAISE EXCEPTION 'service order %: its price is fixed, so are its lines', v_order USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
        END;
        $$;
        CREATE TRIGGER service_order_items_frozen BEFORE INSERT OR UPDATE OR DELETE ON service_order_items
            FOR EACH ROW EXECUTE FUNCTION service_order_items_frozen();

        CREATE OR REPLACE FUNCTION service_order_items_prescription_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF EXISTS (SELECT 1 FROM prescription_items WHERE id = NEW.prescription_item_id)
               AND NOT EXISTS (SELECT 1 FROM service_orders o JOIN prescription_items i ON i.version_id = o.prescription_version_id
                               WHERE o.id = NEW.order_id AND o.kind = 'medicine' AND i.id = NEW.prescription_item_id) THEN
                RAISE EXCEPTION 'service order item: % is not a line of the prescription of order %', NEW.prescription_item_id, NEW.order_id
                    USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER service_order_items_prescription_guard BEFORE INSERT OR UPDATE OF order_id, prescription_item_id ON service_order_items
            FOR EACH ROW WHEN (NEW.prescription_item_id IS NOT NULL) EXECUTE FUNCTION service_order_items_prescription_guard();
        SQL;

    private const string PARTNERS_AND_REPORTS = <<<'SQL'
        ALTER TABLE partners
            ADD COLUMN commission_bp integer NULL,
            ADD CONSTRAINT partners_commission_bp_check CHECK (commission_bp BETWEEN 0 AND 10000);
        ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check;
        ALTER TABLE money_approvals ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout',
                'held_payment','bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value',
                'coupon_cost','step_terms','partner_share'));

        CREATE OR REPLACE FUNCTION partners_share_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF TG_OP = 'INSERT' THEN
                RAISE EXCEPTION 'a partner starts with the share that holds for all' USING ERRCODE = 'check_violation';
            END IF;
            -- As for a setting (013010): decided_at is the time of the transaction that decided, so an old agreement opens nothing.
            IF NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'partner_share' AND a.subject_id = NEW.id AND a.status = 'approved'
                AND a.payload -> 'bp' = coalesce(to_jsonb(NEW.commission_bp), 'null'::jsonb) AND a.decided_at = now()) THEN
                RAISE EXCEPTION 'the share of partner % needs the agreement of a second person in the same transaction', NEW.id USING ERRCODE = 'check_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER partners_share_guard BEFORE UPDATE OF commission_bp ON partners
            FOR EACH ROW WHEN (NEW.commission_bp IS DISTINCT FROM OLD.commission_bp) EXECUTE FUNCTION partners_share_guard();
        CREATE TRIGGER partners_share_born_guard BEFORE INSERT ON partners
            FOR EACH ROW WHEN (NEW.commission_bp IS NOT NULL) EXECUTE FUNCTION partners_share_guard();

        ALTER TABLE partner_users DROP CONSTRAINT partner_users_partner_user_unique;
        CREATE INDEX partner_users_partner_user_index ON partner_users (partner_id, user_id);
        CREATE UNIQUE INDEX partner_users_one_place_unique ON partner_users (user_id) WHERE revoked_at IS NULL;

        ALTER TABLE upload_sessions
            ADD COLUMN service_order_id uuid NULL,
            ADD CONSTRAINT upload_sessions_service_order_person_foreign FOREIGN KEY (service_order_id, person_id)
                REFERENCES service_orders (id, person_id) ON DELETE RESTRICT;
        CREATE INDEX upload_sessions_service_order_index ON upload_sessions (service_order_id, person_id) WHERE service_order_id IS NOT NULL;

        ALTER TABLE vault_items
            ADD COLUMN withdrawn_at timestamptz(6) NULL,
            ADD COLUMN withdrawn_reason text NULL,
            ADD CONSTRAINT vault_items_withdrawn_check CHECK (
                num_nulls(withdrawn_at, withdrawn_reason) IN (0, 2)
                AND (withdrawn_at IS NULL OR (source = 'partner_lab' AND status <> 'active'
                    AND withdrawn_reason IN ('wrong_person','wrong_file','unreadable'))));
        -- Q: what a lab took back lately, for the doctors who had read it.
        CREATE INDEX vault_items_withdrawn_index ON vault_items (withdrawn_at DESC) WHERE withdrawn_at IS NOT NULL;

        CREATE OR REPLACE FUNCTION vault_items_withdrawn_guard() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            IF (NEW.withdrawn_at, NEW.withdrawn_reason) IS DISTINCT FROM (OLD.withdrawn_at, OLD.withdrawn_reason) THEN
                RAISE EXCEPTION 'vault item % was withdrawn and stays so', OLD.id USING ERRCODE = 'restrict_violation';
            END IF;
            RETURN NEW;
        END;
        $$;
        CREATE TRIGGER vault_items_withdrawn_guard BEFORE UPDATE ON vault_items
            FOR EACH ROW WHEN (OLD.withdrawn_at IS NOT NULL) EXECUTE FUNCTION vault_items_withdrawn_guard();
        SQL;

    /** @param literal-string $list */
    private function refundReasons(string $list): void
    {
        DB::unprepared("ALTER TABLE refunds DROP CONSTRAINT refunds_reason_code_check,
            ADD CONSTRAINT refunds_reason_code_check CHECK (reason_code IN ({$list}))");
    }

    /**
     * The body of 013010 with this list of settings in it (SettingsService::SECOND_PERSON_KEYS).
     *
     * @param  literal-string  $keys
     */
    private function secondPersonFor(string $keys): void
    {
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION setting_changes_second_person() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.key <> ALL (ARRAY[{$keys}]) THEN
                    RETURN NEW;
                END IF;
                IF NEW.effective_from > NEW.changed_at THEN
                    RAISE EXCEPTION 'setting % needs a second person and counts at once, never from a later day', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                -- decided_at is the time of the transaction that decided (money_approvals_guard), so an old agreement opens nothing.
                IF NOT EXISTS (SELECT 1 FROM money_approvals a WHERE a.kind = 'setting_value' AND a.status = 'approved'
                    AND a.payload ->> 'key' = NEW.key AND a.payload -> 'value' = coalesce(NEW.new_value, 'null'::jsonb)
                    AND a.decided_by = NEW.changed_by AND a.decided_at = now()) THEN
                    RAISE EXCEPTION 'setting % needs the agreement of a second person in the same transaction', NEW.key
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            SQL);
    }

    public function down(): void
    {
        $kept = DB::table('service_orders')->where(static fn ($order) => $order->whereNotNull('priced_at')->orWhereNotNull('sent_at'))->count()
            + DB::table('vault_items')->whereNotNull('withdrawn_at')->count()
            + DB::table('money_approvals')->where('kind', 'partner_share')->count();
        if ($kept > 0) {
            throw new RuntimeException("022000: {$kept} order(s) were sent or have a fixed price, or a report was withdrawn, or the share of a partner was asked about; this rollback would lose that. "
                .'Switch the module off instead (setting services.enabled_kinds = none) and finish the open orders.');
        }

        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        RowVersion::unguard('partners');
        $this->refundReasons(self::OLD_REFUND_REASONS);
        $this->secondPersonFor("'money.two_person_threshold_taka','tokens.per_taka','tokens.max_earn_bp','invite.reward_tokens','invite.reward_tokens_new_user'");
        DB::unprepared(<<<'SQL'
            DROP INDEX checkouts_one_living_sale_unique;

            DROP TRIGGER vault_items_withdrawn_guard ON vault_items;
            DROP FUNCTION vault_items_withdrawn_guard();
            ALTER TABLE vault_items DROP CONSTRAINT vault_items_withdrawn_check, DROP COLUMN withdrawn_reason, DROP COLUMN withdrawn_at;
            DROP INDEX upload_sessions_service_order_index;
            ALTER TABLE upload_sessions DROP CONSTRAINT upload_sessions_service_order_person_foreign, DROP COLUMN service_order_id;
            DROP INDEX partner_users_one_place_unique, partner_users_partner_user_index;
            ALTER TABLE partner_users ADD CONSTRAINT partner_users_partner_user_unique UNIQUE (partner_id, user_id);
            DROP TRIGGER partners_share_born_guard ON partners;
            DROP TRIGGER partners_share_guard ON partners;
            DROP FUNCTION partners_share_guard();
            ALTER TABLE partners DROP CONSTRAINT partners_commission_bp_check, DROP COLUMN commission_bp;
            ALTER TABLE money_approvals DROP CONSTRAINT money_approvals_kind_check;
            ALTER TABLE money_approvals ADD CONSTRAINT money_approvals_kind_check CHECK (kind IN ('due_waiver','wallet_adjustment','wallet_payout',
                'held_payment','bank_panel','item_failed','left_share','last_payout','left_account','payout_hold_lift','setting_value',
                'coupon_cost','step_terms'));

            DROP TRIGGER service_order_items_prescription_guard ON service_order_items;
            DROP TRIGGER service_order_items_frozen ON service_order_items;
            DROP FUNCTION service_order_items_prescription_guard();
            DROP FUNCTION service_order_items_frozen();
            DROP INDEX service_order_items_service_unique, service_order_items_prescription_item_unique, service_order_items_prescription_item_id_index;
            ALTER TABLE service_order_items
                DROP CONSTRAINT service_order_items_one_thing_check,
                DROP CONSTRAINT service_order_items_prescription_item_id_foreign,
                DROP COLUMN prescription_item_id,
                ADD CONSTRAINT service_order_items_one_thing_check CHECK (num_nonnulls(partner_service_id, medicine_id) = 1);

            ALTER TABLE service_order_events DROP CONSTRAINT service_order_events_step_check, DROP COLUMN step;
            DROP TRIGGER service_order_born_unpriced ON service_orders;
            DROP TRIGGER service_order_price_guard ON service_orders;
            DROP TRIGGER service_orders_area_level_guard ON service_orders;
            DROP FUNCTION service_order_born_unpriced();
            DROP FUNCTION service_order_price_guard();
            DROP INDEX service_orders_one_living_medicine_unique, service_orders_partner_queue_index, service_orders_partner_id_index,
                service_orders_upazila_id_index, service_orders_created_index, service_orders_pay_by_index, service_orders_waiting_index,
                service_orders_refund_open_index;
            -- By name: a CHECK over several columns goes with a column only by luck.
            ALTER TABLE service_orders
                DROP CONSTRAINT service_orders_refund_check, DROP CONSTRAINT service_orders_partner_money_check,
                DROP CONSTRAINT service_orders_step_check, DROP CONSTRAINT service_orders_paid_before_yes_check,
                DROP CONSTRAINT service_orders_seen_check, DROP CONSTRAINT service_orders_sent_check,
                DROP CONSTRAINT service_orders_priced_check, DROP CONSTRAINT service_orders_window_check,
                DROP CONSTRAINT service_orders_upazila_id_foreign,
                DROP COLUMN contact_hidden_at, DROP COLUMN visitor_phone_enc, DROP COLUMN visitor_name_enc, DROP COLUMN refund_settled_at,
                DROP COLUMN refund_decided_at, DROP COLUMN refund_reason, DROP COLUMN refund_bp, DROP COLUMN partner_back_taka,
                DROP COLUMN partner_share_taka, DROP COLUMN commission_bp, DROP COLUMN step, DROP COLUMN wanted_to, DROP COLUMN wanted_from,
                DROP COLUMN upazila_id, DROP COLUMN pay_by, DROP COLUMN sent_at, DROP COLUMN priced_at;
            CREATE INDEX service_orders_partner_queue_index ON service_orders (partner_id, status, created_at DESC);
            DROP SEQUENCE service_order_number_seq;

            CREATE OR REPLACE FUNCTION service_orders_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    -- An unknown status falls through to service_orders_status_check.
                    IF NEW.status IN ('accepted','scheduled','in_progress','completed','cancelled','rejected') THEN
                        RAISE EXCEPTION 'a service order is created requested, not %: every later status goes through the status machine', NEW.status
                            USING ERRCODE = 'check_violation';
                    END IF;
                    RETURN NEW;
                END IF;
                IF (NEW.number, NEW.kind, NEW.person_id, NEW.ordered_by, NEW.partner_id)
                   IS DISTINCT FROM (OLD.number, OLD.kind, OLD.person_id, OLD.ordered_by, OLD.partner_id) THEN
                    RAISE EXCEPTION 'service order %: number, kind, person, orderer and partner never change', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF OLD.checkout_id IS NOT NULL AND NEW.checkout_id IS DISTINCT FROM OLD.checkout_id THEN
                    RAISE EXCEPTION 'service order %: its checkout is set once and never changes', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT (
                    (OLD.status = 'requested' AND NEW.status IN ('accepted','rejected','cancelled'))
                    OR (OLD.status = 'accepted' AND NEW.status IN ('scheduled','in_progress','cancelled'))
                    OR (OLD.status = 'scheduled' AND NEW.status IN ('in_progress','cancelled'))
                    OR (OLD.status = 'in_progress' AND NEW.status = 'completed')) THEN
                    RAISE EXCEPTION 'service order % may not move from % to %', OLD.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            $$;
            SQL);
    }
};
