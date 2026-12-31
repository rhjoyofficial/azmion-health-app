<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WP-22b, medicine orders (plan-WP-22 decisions 3, 4 and 6).
 *
 * - service_order_items.is_available: does the pharmacy have this medicine? NULL until it has answered, and on every line of a lab.
 * - service_order_items.pieces: how many tablets or capsules it sends. The line itself is one supply with one price in whole taka, because
 *   a single tablet often costs less than one. NULL where the paper names nothing that can be counted (a syrup, a cream).
 * - service_orders.call_due_at: the paper was replaced or cancelled when the parcel was on its way, and our office has to phone.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE service_order_items
                ADD COLUMN is_available boolean NULL,
                ADD COLUMN pieces integer NULL,
                ADD CONSTRAINT service_order_items_pieces_check CHECK (pieces IS NULL OR (pieces > 0 AND is_available IS TRUE)),
                ADD CONSTRAINT service_order_items_missing_check CHECK (is_available IS NOT FALSE OR line_total_taka = 0),
                ADD CONSTRAINT service_order_items_answer_check CHECK (partner_service_id IS NULL OR is_available IS NULL);
            ALTER TABLE service_orders
                ADD COLUMN call_due_at timestamptz(6) NULL,
                ADD CONSTRAINT service_orders_call_check CHECK (call_due_at IS NULL OR kind = 'medicine');
            -- Q: the parcels our office has to phone about.
            CREATE INDEX service_orders_call_index ON service_orders (call_due_at) WHERE call_due_at IS NOT NULL;
            -- Q: was this paper delivered before, and which orders hang on it.
            CREATE INDEX service_orders_paper_index ON service_orders (prescription_version_id, status) WHERE prescription_version_id IS NOT NULL;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (SELECT 1 FROM service_order_items WHERE is_available IS NOT NULL) THEN
                    RAISE EXCEPTION 'a pharmacy has answered an order: what it has and what it does not have would be lost' USING ERRCODE = 'restrict_violation';
                END IF;
            END;
            $$;
            DROP INDEX service_orders_paper_index;
            DROP INDEX service_orders_call_index;
            ALTER TABLE service_orders DROP CONSTRAINT service_orders_call_check, DROP COLUMN call_due_at;
            ALTER TABLE service_order_items DROP CONSTRAINT service_order_items_answer_check, DROP CONSTRAINT service_order_items_missing_check,
                DROP CONSTRAINT service_order_items_pieces_check, DROP COLUMN pieces, DROP COLUMN is_available;
            SQL);
    }
};
