<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * M13 service orders (spec/02 section 14; FR-SVC-01, 03, 04, 10; FR-RX-09; FR-BKG-10): service_orders,
 * service_order_items, service_order_events (APPEND-ONLY).
 *
 * service_orders
 * - Spec CHECKs, number UNIQUE (the SO- generator is WP-22, plan decision 29); BR-05: a medicine order carries a
 *   consent record (service_orders_consent_check).
 * - Composite FKs (plan decision 5): (checkout_id, id) -> checkouts (id, purpose_id) (the checkout is for this
 *   order) and (consent_record_id, person_id) -> consent_records (id, person_id) (the consent is the person's own).
 *   Extra (departure): (checkout_id, person_id) -> checkouts (id, person_id), as decision 5 does for
 *   package_purchases (the checkout is the ordered-for person's).
 * - UNIQUE (id, partner_id) and UNIQUE (id, person_id): targets of the lead's composite FKs in 001900
 *   (prescription_shares, vault_items) and of entitlement_usages / insurance_claims here.
 * - R2: created 'requested'; status moves requested -> accepted | rejected | cancelled, accepted -> scheduled |
 *   in_progress | cancelled, scheduled -> in_progress | cancelled, in_progress -> completed; completed, cancelled
 *   and rejected are final. DELETE and TRUNCATE refused (health record retention gets its own path).
 * - Extra (departure): number, kind, person_id, ordered_by and partner_id never change; checkout_id is set once;
 *   a scheduled order says when (service_orders_scheduled_check).
 *
 * service_order_items
 * - Spec CHECKs; line_total_taka also >= 0 on its own (money convention). Trigger (plan decision 5, a pair a
 *   composite FK cannot reach): a partner service belongs to the order's partner. Extra: a medicine line sits only
 *   on a 'medicine' order; order_id never changes. Order kind, order partner and service partner are immutable, so
 *   no lock is needed. order_id CASCADE as spec/02 says (orders are never deleted, so it never fires).
 *
 * service_order_events (plan decision 14)
 * - Append-only (UPDATE, DELETE, TRUNCATE refused). from_status NULL (the first event), to_status NOT NULL, both from
 *   the service_orders status list.
 * - by_user_id -> users RESTRICT, not SET NULL (departure from decision 4): SET NULL is an UPDATE, which the
 *   append-only trigger refuses anyway; users are tombstoned, never deleted.
 */
return new class extends Migration
{
    private const string ORDER_STATUSES = "('requested','accepted','scheduled','in_progress','completed','cancelled','rejected')";

    public function up(): void
    {
        $statuses = self::ORDER_STATUSES;

        DB::unprepared(<<<SQL
            CREATE TABLE service_orders (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                number text NOT NULL,
                kind text NOT NULL,
                person_id uuid NOT NULL,
                ordered_by uuid NOT NULL,
                partner_id uuid NOT NULL,
                prescription_version_id uuid NULL,
                consent_record_id uuid NULL,
                status text NOT NULL,
                scheduled_for timestamptz(6) NULL,
                address_enc text NULL,
                checkout_id uuid NULL,
                total_taka bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT service_orders_person_id_foreign FOREIGN KEY (person_id) REFERENCES persons (id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_ordered_by_foreign FOREIGN KEY (ordered_by) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_partner_id_foreign FOREIGN KEY (partner_id) REFERENCES partners (id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_prescription_version_id_foreign FOREIGN KEY (prescription_version_id)
                    REFERENCES prescription_versions (id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_consent_person_foreign FOREIGN KEY (consent_record_id, person_id)
                    REFERENCES consent_records (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_checkout_purpose_foreign FOREIGN KEY (checkout_id, id)
                    REFERENCES checkouts (id, purpose_id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_checkout_person_foreign FOREIGN KEY (checkout_id, person_id)
                    REFERENCES checkouts (id, person_id) ON DELETE RESTRICT,
                CONSTRAINT service_orders_number_unique UNIQUE (number),
                CONSTRAINT service_orders_id_partner_unique UNIQUE (id, partner_id),
                CONSTRAINT service_orders_id_person_unique UNIQUE (id, person_id),
                CONSTRAINT service_orders_kind_check CHECK (kind IN
                    ('lab_home_collection','lab_walk_in','medicine','nursing','physio','clinic_visit')),
                CONSTRAINT service_orders_consent_check CHECK (kind <> 'medicine' OR consent_record_id IS NOT NULL),
                CONSTRAINT service_orders_status_check CHECK (status IN {$statuses}),
                CONSTRAINT service_orders_scheduled_check CHECK (status <> 'scheduled' OR scheduled_for IS NOT NULL),
                CONSTRAINT service_orders_total_taka_check CHECK (total_taka >= 0)
            );
            -- Q: partner order queue, partner sees only own (also serves the partner_id foreign key).
            CREATE INDEX service_orders_partner_queue_index ON service_orders (partner_id, status, created_at DESC);
            -- Q: my orders (also serves the person_id foreign key).
            CREATE INDEX service_orders_person_index ON service_orders (person_id, created_at DESC);
            -- Q: admin order tracking.
            CREATE INDEX service_orders_status_index ON service_orders (status);
            CREATE INDEX service_orders_ordered_by_index ON service_orders (ordered_by);
            CREATE INDEX service_orders_prescription_version_id_index ON service_orders (prescription_version_id)
                WHERE prescription_version_id IS NOT NULL;
            -- Serves the composite consent FK.
            CREATE INDEX service_orders_consent_index ON service_orders (consent_record_id, person_id)
                WHERE consent_record_id IS NOT NULL;
            -- Serves both composite checkout FKs.
            CREATE INDEX service_orders_checkout_index ON service_orders (checkout_id) WHERE checkout_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION service_orders_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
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
            \$\$;
            CREATE TRIGGER service_orders_guard BEFORE INSERT OR UPDATE ON service_orders
                FOR EACH ROW EXECUTE FUNCTION service_orders_guard();

            CREATE OR REPLACE FUNCTION service_orders_delete_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'service_orders: TRUNCATE refused' USING ERRCODE = 'restrict_violation';
                END IF;
                RAISE EXCEPTION 'service order % is never deleted (it is cancelled or rejected)', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END;
            \$\$;
            CREATE TRIGGER service_orders_delete_guard BEFORE DELETE ON service_orders
                FOR EACH ROW EXECUTE FUNCTION service_orders_delete_guard();
            CREATE TRIGGER service_orders_no_truncate BEFORE TRUNCATE ON service_orders
                FOR EACH STATEMENT EXECUTE FUNCTION service_orders_delete_guard();

            CREATE TABLE service_order_items (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                order_id uuid NOT NULL,
                partner_service_id uuid NULL,
                medicine_id uuid NULL,
                name_snapshot text NOT NULL,
                quantity integer NOT NULL,
                unit_price_taka bigint NOT NULL,
                line_total_taka bigint NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                updated_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT service_order_items_order_id_foreign FOREIGN KEY (order_id) REFERENCES service_orders (id) ON DELETE CASCADE,
                CONSTRAINT service_order_items_partner_service_id_foreign FOREIGN KEY (partner_service_id)
                    REFERENCES partner_services (id) ON DELETE RESTRICT,
                CONSTRAINT service_order_items_medicine_id_foreign FOREIGN KEY (medicine_id) REFERENCES medicines (id) ON DELETE RESTRICT,
                CONSTRAINT service_order_items_one_thing_check CHECK (num_nonnulls(partner_service_id, medicine_id) = 1),
                CONSTRAINT service_order_items_quantity_check CHECK (quantity > 0),
                CONSTRAINT service_order_items_unit_price_taka_check CHECK (unit_price_taka >= 0),
                CONSTRAINT service_order_items_line_total_taka_check CHECK (line_total_taka >= 0),
                CONSTRAINT service_order_items_line_total_check CHECK (line_total_taka = quantity * unit_price_taka)
            );
            -- Q: an order's lines (also serves the order_id foreign key).
            CREATE INDEX service_order_items_order_id_index ON service_order_items (order_id);
            CREATE INDEX service_order_items_partner_service_id_index ON service_order_items (partner_service_id)
                WHERE partner_service_id IS NOT NULL;
            CREATE INDEX service_order_items_medicine_id_index ON service_order_items (medicine_id) WHERE medicine_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION service_order_items_guard() RETURNS trigger
            LANGUAGE plpgsql AS \$\$
            DECLARE
                o record;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.order_id IS DISTINCT FROM OLD.order_id THEN
                    RAISE EXCEPTION 'service order item %: its order never changes', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;
                SELECT kind, partner_id INTO o FROM service_orders WHERE id = NEW.order_id;
                IF NOT FOUND THEN
                    RETURN NEW; -- the order FK reports it
                END IF;
                IF NEW.partner_service_id IS NOT NULL AND NOT EXISTS (
                    SELECT 1 FROM partner_services WHERE id = NEW.partner_service_id AND partner_id = o.partner_id)
                   AND EXISTS (SELECT 1 FROM partner_services WHERE id = NEW.partner_service_id) THEN
                    RAISE EXCEPTION 'service order item: partner service % is not a service of the order''s partner %',
                        NEW.partner_service_id, o.partner_id USING ERRCODE = 'check_violation';
                END IF;
                IF NEW.medicine_id IS NOT NULL AND o.kind <> 'medicine' THEN
                    RAISE EXCEPTION 'service order item: a medicine line belongs only on a medicine order (order kind %)', o.kind
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER service_order_items_guard BEFORE INSERT OR UPDATE OF order_id, partner_service_id, medicine_id
                ON service_order_items
                FOR EACH ROW EXECUTE FUNCTION service_order_items_guard();

            CREATE TABLE service_order_events (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                order_id uuid NOT NULL,
                from_status text NULL,
                to_status text NOT NULL,
                by_user_id uuid NULL,
                note text NULL,
                at timestamptz(6) NOT NULL,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                CONSTRAINT service_order_events_order_id_foreign FOREIGN KEY (order_id) REFERENCES service_orders (id) ON DELETE CASCADE,
                CONSTRAINT service_order_events_by_user_id_foreign FOREIGN KEY (by_user_id) REFERENCES users (id) ON DELETE RESTRICT,
                CONSTRAINT service_order_events_from_status_check CHECK (from_status IN {$statuses}),
                CONSTRAINT service_order_events_to_status_check CHECK (to_status IN {$statuses})
            );
            -- Q: an order's timeline (also serves the order_id foreign key).
            CREATE INDEX service_order_events_order_index ON service_order_events (order_id, at);
            CREATE INDEX service_order_events_by_user_id_index ON service_order_events (by_user_id) WHERE by_user_id IS NOT NULL;
            CREATE TRIGGER service_order_events_append_only BEFORE UPDATE OR DELETE ON service_order_events
                FOR EACH ROW EXECUTE FUNCTION core_refuse_change();
            CREATE TRIGGER service_order_events_no_truncate BEFORE TRUNCATE ON service_order_events
                FOR EACH STATEMENT EXECUTE FUNCTION core_refuse_change();
            SQL);
    }

    public function down(): void
    {
        // Dropping a table drops its triggers; core_refuse_change() is shared and stays.
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS service_order_events;
            DROP TABLE IF EXISTS service_order_items;
            DROP TABLE IF EXISTS service_orders;
            DROP FUNCTION IF EXISTS service_order_items_guard();
            DROP FUNCTION IF EXISTS service_orders_delete_guard();
            DROP FUNCTION IF EXISTS service_orders_guard();
            SQL);
    }
};
