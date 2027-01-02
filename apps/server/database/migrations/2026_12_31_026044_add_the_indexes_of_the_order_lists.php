<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Three lists of the orders at the partners read far too much once there are many (findings 26, 27 and 29 of the walk of 2 Jan). Measured
 * with 200,000 orders, pages of memory before and after: the money owed to the partners 82,384 and 1,898, a kind nobody has ordered 5,468
 * and 3, the orders of a partner that are over 5,512 and 30. The price: one new order writes 14 lines of 1,505 bytes into the log of the
 * database where it wrote 12 of 1,163, and the three take 37 MB of disk where the one that goes took 1.3 MB.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- Q: what we owe each partner, ready and waiting, from the index alone. It begins with the partner, so it also does the work
            -- of the plain index on the partner (the foreign key, the orders of one partner), which goes.
            CREATE INDEX service_orders_partner_money_index ON service_orders (partner_id)
                INCLUDE (partner_share_taka, partner_back_taka, status, refund_settled_at);
            DROP INDEX service_orders_partner_id_index;
            -- Q: the orders of one kind for the office, newest first.
            CREATE INDEX service_orders_kind_index ON service_orders (kind, created_at DESC, id DESC);
            -- Q: the orders of a partner that are over, newest first. The index of its queue has the status before the time.
            CREATE INDEX service_orders_partner_over_index ON service_orders (partner_id, sent_at DESC, id DESC)
                WHERE sent_at IS NOT NULL AND status IN ('completed','cancelled','rejected');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX service_orders_partner_id_index ON service_orders (partner_id);
            DROP INDEX service_orders_partner_over_index, service_orders_kind_index, service_orders_partner_money_index;
            SQL);
    }
};
