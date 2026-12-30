<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Three questions of plan-WP-16 that no index answered; no data changes.
 *
 * - queue_entries_moment_index: the calls of a day for the office. "A doctor now" has no slot, so it stands where its doctor came, and
 *   before that where the patient came into the line (CallHeads).
 * - bookings_before_call_index: booked consults of any age that nobody could judge, the oldest first (WaitsForOffice).
 * - call_invites_phone_hash_index: every invitation to a number, taken or not, for the copy of the data and for the deletion
 *   (CallCopy, CallSection). The two older indexes know live invitations only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE INDEX queue_entries_moment_index ON queue_entries ((coalesce(assigned_at, entered_at)));
            CREATE INDEX bookings_before_call_index ON bookings (scheduled_start, id) WHERE status IN ('confirmed', 'assigned');
            CREATE INDEX call_invites_phone_hash_index ON call_invites (phone_hash);
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP INDEX queue_entries_moment_index, bookings_before_call_index, call_invites_phone_hash_index');
    }
};
