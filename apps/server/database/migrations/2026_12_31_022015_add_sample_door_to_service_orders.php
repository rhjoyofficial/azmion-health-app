<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * An order is never deleted, its lines are frozen and its history is append-only, with one door (plan-WP-22, sample data; the way of
 * 2026_12_24_012030 and 2026_12_30_016100). An order names its person, its partner and its basket, RESTRICT, so on a practice machine one
 * order at a sample lab would keep all three for ever. While the reset of sample data has its flag on, an order may go when its PATIENT is
 * a sample. A sample partner is not enough: what a real person ordered stays. The lines and the history go before the order, because their
 * doors look at it. Nothing changes by this door, and no table is emptied.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION service_orders_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'service_orders: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                IF coalesce(current_setting('dorodi.sample_reset', true), '') = 'on' AND EXISTS (SELECT 1 FROM persons p WHERE p.id = OLD.person_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'service order % is never deleted (it is cancelled or rejected)', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            CREATE OR REPLACE FUNCTION service_order_events_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM service_orders o JOIN persons p ON p.id = o.person_id WHERE o.id = OLD.order_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'append-only table %: % refused', TG_TABLE_NAME, TG_OP USING ERRCODE = 'restrict_violation';
            END;
            $$;
            DROP TRIGGER service_order_events_append_only ON service_order_events;
            CREATE TRIGGER service_order_events_append_only BEFORE UPDATE OR DELETE ON service_order_events
                FOR EACH ROW EXECUTE FUNCTION service_order_events_guard();
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION service_order_items_frozen() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                v_order uuid := CASE WHEN TG_OP = 'DELETE' THEN OLD.order_id ELSE NEW.order_id END;
                v_priced timestamptz;
                v_status text;
            BEGIN
                IF TG_OP = 'DELETE' AND coalesce(current_setting('dorodi.sample_reset', true), '') = 'on'
                   AND EXISTS (SELECT 1 FROM service_orders o JOIN persons p ON p.id = o.person_id WHERE o.id = OLD.order_id AND p.is_sample) THEN
                    RETURN OLD;
                END IF;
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
            SQL);
    }

    /** The guards of 001610 and 022000 again, word for word. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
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
            SQL);
        DB::unprepared(<<<'SQL'
            DROP TRIGGER service_order_events_append_only ON service_order_events;
            CREATE TRIGGER service_order_events_append_only BEFORE UPDATE OR DELETE ON service_order_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            DROP FUNCTION service_order_events_guard();
            CREATE OR REPLACE FUNCTION service_orders_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'service_orders: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                RAISE EXCEPTION 'service order % is never deleted (it is cancelled or rejected)', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END;
            $$;
            SQL);
    }
};
