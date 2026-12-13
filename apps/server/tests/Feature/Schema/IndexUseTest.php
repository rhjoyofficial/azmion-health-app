<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Each hot "Q:" query of spec/02 for the WP-03 and WP-04 tables is served by the index built for it (plan-WP-03 and
 * plan-WP-04 proof).
 * The tables are near empty in a test, so the planner would rightly pick a sequential scan; `enable_seqscan = off`
 * (SET LOCAL: this test's transaction only) makes it show which index it CAN use. A missing or unusable index
 * shows up as the expected index name missing from the plan.
 */

const INDEX_USE_ID = '0194b3a0-0000-7000-8000-0000000000aa';

/** @return string The plan as text, one node per line. */
function indexUsePlan(string $sql, array $bindings = []): string
{
    // Fresh statistics for every table the query reads (inside this test's transaction, rolled back after): rows other
    // tests committed and deleted (the race tests) leave statistics that let PostgreSQL 18 pick a skip scan on an
    // unrelated index whose cost on a near-empty table is close (13 Dec, bookings_id_doctor_unique; flaky 1 run in 5).
    preg_match_all('/\b(?:FROM|JOIN)\s+([a-z_]+)/i', $sql, $tables);
    foreach (array_unique($tables[1]) as $table) {
        DB::statement('ANALYZE '.$table);
    }
    DB::statement('SET LOCAL enable_seqscan = off');

    return collect(DB::select('EXPLAIN '.$sql, $bindings))->map(fn (object $row): string => $row->{'QUERY PLAN'})->implode("\n");
}

it('serves each hot query with its own index', function (string $sql, array $bindings, string|array $index): void {
    $plan = indexUsePlan($sql, $bindings);

    // Where spec/02 builds two indexes that both serve the query, either is right; which one the planner picks
    // depends on the table statistics left by earlier tests (verifier round 1: order-dependent failure).
    expect(collect((array) $index)->contains(fn (string $name): bool => str_contains($plan, $name)))
        ->toBeTrue("no expected index in the plan:\n{$plan}");
})->with([
    'latest OTP code to verify (FR-FND-05)' => [
        "SELECT * FROM otp_codes WHERE phone_hash = '\\x00'::bytea AND purpose = 'login' ORDER BY created_at DESC LIMIT 1",
        [], 'otp_codes_lookup_index',
    ],
    'roles of a user at login' => [
        'SELECT * FROM user_roles WHERE user_id = ? AND revoked_at IS NULL', [INDEX_USE_ID],
        ['user_roles_user_active_index', 'user_roles_active_unique'],
    ],
    'devices logged in' => [
        'SELECT * FROM device_sessions WHERE user_id = ? AND revoked_at IS NULL', [INDEX_USE_ID], 'device_sessions_user_active_index',
    ],
    'emergency access review queue' => [
        'SELECT * FROM emergency_accesses WHERE reviewed_at IS NULL ORDER BY opened_at LIMIT 50', [], 'emergency_accesses_review_queue_index',
    ],
    'current state of each consent' => [
        'SELECT * FROM consent_current WHERE person_id = ?', [INDEX_USE_ID], 'consent_records_current_index',
    ],
    'next open slot of a doctor (FR-BKG-01)' => [
        "SELECT * FROM slots WHERE doctor_id = ? AND status = 'open' AND starts_at > now() ORDER BY starts_at LIMIT 1",
        [INDEX_USE_ID], 'slots_open_index',
    ],
    'first free duty doctor (FR-BKG-03)' => [
        "SELECT * FROM duty_shift_members WHERE duty_shift_id = ? AND availability = 'available' ORDER BY last_assigned_at NULLS FIRST LIMIT 1 FOR UPDATE SKIP LOCKED",
        [INDEX_USE_ID], 'duty_shift_members_duty_shift_id_availability',
    ],
    'my bookings' => [
        'SELECT * FROM bookings WHERE person_id = ? ORDER BY scheduled_start DESC LIMIT 20', [INDEX_USE_ID], 'bookings_person_index',
    ],
    'doctor today queue (FR-DPT-01)' => [
        "SELECT * FROM bookings WHERE doctor_id = ? AND status IN ('confirmed','assigned','in_call')
            AND scheduled_start >= '2027-01-15 00:00+06' AND scheduled_start < '2027-01-16 00:00+06' ORDER BY scheduled_start",
        [INDEX_USE_ID], 'bookings_doctor_queue_index',
    ],
    'next patient in the instant queue (FR-BKG-03)' => [
        "SELECT * FROM queue_entries WHERE speciality_id = ? AND status = 'waiting' ORDER BY priority DESC, entered_at LIMIT 1",
        [INDEX_USE_ID], 'queue_entries_waiting_index',
    ],

    // WP-04, spec/02 section 6 (M05 Calls).
    "doctor's past consults" => [
        'SELECT * FROM consults WHERE doctor_id = ? ORDER BY started_at DESC LIMIT 20', [INDEX_USE_ID], 'consults_doctor_started_index',
    ],
    "patient's consult list" => [
        'SELECT * FROM consults WHERE person_id = ? ORDER BY started_at DESC LIMIT 20', [INDEX_USE_ID], 'consults_person_started_index',
    ],
    'live ops board' => [
        "SELECT * FROM consults WHERE status IN ('waiting','in_progress','interrupted')", [], 'consults_live_index',
    ],
    // The active-rule UNIQUE has the same columns and its predicate (is_active) holds here, so it serves too.
    'recording mode lookup when a consult is created (FR-CALL-09)' => [
        "SELECT * FROM recording_mode_rules WHERE speciality_id = ? AND booking_kind = 'scheduled' AND is_active", [INDEX_USE_ID],
        ['recording_mode_rules_lookup_index', 'recording_mode_rules_one_active_unique'],
    ],
    'recordings retention sweep' => [
        'SELECT * FROM recordings WHERE deleted_at IS NULL AND retention_until < now() ORDER BY retention_until LIMIT 100', [],
        'recordings_retention_index',
    ],
    'recording access log of one recording (DR-23)' => [
        'SELECT * FROM recording_access_logs WHERE recording_id = ? ORDER BY started_at DESC LIMIT 50', [INDEX_USE_ID],
        'recording_access_logs_recording_started_index',
    ],
    'recordings one user opened' => [
        'SELECT * FROM recording_access_logs WHERE user_id = ? ORDER BY started_at DESC LIMIT 50', [INDEX_USE_ID],
        'recording_access_logs_user_started_index',
    ],
    'messages in a call (FR-CALL-06)' => [
        'SELECT * FROM call_messages WHERE consult_id = ? ORDER BY sent_at', [INDEX_USE_ID], 'call_messages_consult_sent_index',
    ],

    // Section 7 (M06 Prescription).
    'my prescriptions' => [
        'SELECT * FROM prescriptions WHERE person_id = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID], 'prescriptions_person_created_index',
    ],
    'medicine search by brand as the doctor types (F9)' => [
        "SELECT * FROM medicines WHERE brand_name ILIKE '%napa%' LIMIT 20", [], 'medicines_brand_name_trgm_index',
    ],
    'medicine search by generic name as the doctor types (F9)' => [
        "SELECT * FROM medicines WHERE generic_name % 'paracetamol' LIMIT 20", [], 'medicines_generic_name_trgm_index',
    ],
    // pg_trgm's GIN class also answers equality (pg_trgm 1.6), so the trigram index on generic_name serves too.
    'medicine rule and interaction lookup by generic name' => [
        "SELECT * FROM medicines WHERE generic_name = 'Paracetamol'", [],
        ['medicines_generic_name_index', 'medicines_generic_name_trgm_index'],
    ],

    // Section 8 (M07 Health record vault).
    // The full person_id index (kept for the persons RESTRICT check) answers the filter as well; the list index
    // also gives the order. Either is a correct plan.
    'vault list, newest first' => [
        "SELECT * FROM vault_items WHERE person_id = ? AND status = 'active' ORDER BY occurred_on DESC LIMIT 20", [INDEX_USE_ID],
        ['vault_items_person_list_index', 'vault_items_person_index'],
    ],
    'timeline cursor page (FR-VLT-03)' => [
        "SELECT * FROM timeline_entries WHERE person_id = ? AND (occurred_at, id) < ('2027-01-15 00:00+06', ?)
            ORDER BY occurred_at DESC, id DESC LIMIT 20",
        [INDEX_USE_ID, INDEX_USE_ID], 'timeline_entries_person_page_index',
    ],
    'chart of one value over time (FR-VLT-08)' => [
        "SELECT * FROM observations WHERE person_id = ? AND code = 'hba1c' ORDER BY observed_at", [INDEX_USE_ID],
        'observations_person_code_index',
    ],
    'duty doctor critical alert list' => [
        'SELECT * FROM critical_alerts WHERE acknowledged_at IS NULL ORDER BY raised_at', [], 'critical_alerts_unacknowledged_index',
    ],
    // The unacknowledged index's predicate is implied here too (acknowledged_at IS NULL), so it also serves.
    'critical alert escalation job (RT-35)' => [
        "SELECT * FROM critical_alerts WHERE acknowledged_at IS NULL AND escalated_at IS NULL AND raised_at < now() - interval '10 minutes'",
        [], ['critical_alerts_escalation_index', 'critical_alerts_unacknowledged_index'],
    ],

    // Section 9 (M08 Payments).
    // The no-overlap EXCLUDE constraint is a GiST index led by the same equality columns, so it serves too.
    'fee lookup (BR-08)' => [
        "SELECT * FROM fee_schedules WHERE speciality_id = ? AND booking_kind = 'scheduled' AND mode = 'video' AND valid_from <= now()
            ORDER BY valid_from DESC LIMIT 1",
        [INDEX_USE_ID], ['fee_schedules_lookup_index', 'fee_schedules_no_overlap'],
    ],
    'checkout of this booking' => [
        "SELECT * FROM checkouts WHERE purpose_type = 'booking' AND purpose_id = ?", [INDEX_USE_ID], 'checkouts_purpose_index',
    ],
    'payment timeout job' => [
        "SELECT * FROM payments WHERE status IN ('initiated','pending') AND created_at < now() - interval '30 minutes'", [],
        'payments_timeout_index',
    ],
    'refund queue' => [
        "SELECT * FROM refunds WHERE status IN ('requested','approved','initiated')", [], 'refunds_queue_index',
    ],
    // The full (person_id, created_at) index answers the person filter as well.
    "open dues at the next booking's quote (CR-08)" => [
        "SELECT * FROM patient_dues WHERE person_id = ? AND status = 'open'", [INDEX_USE_ID],
        ['patient_dues_open_index', 'patient_dues_person_index'],
    ],
    // A status other than 'open': for 'open' the partial open-dues index serves the filter too.
    'finance dues list' => [
        "SELECT * FROM patient_dues WHERE status = 'waived' ORDER BY created_at DESC LIMIT 50", [], 'patient_dues_status_index',
    ],
    'withdrawal requests to decide (FR-PAY-10)' => [
        "SELECT * FROM withdrawal_requests WHERE status = 'requested' ORDER BY created_at LIMIT 50", [], 'withdrawal_requests_status_index',
    ],
    'settlement recon queue' => [
        "SELECT * FROM settlement_rows WHERE match_status <> 'matched'", [], 'settlement_rows_queue_index',
    ],
    'settlement row by tran_id' => [
        "SELECT * FROM settlement_rows WHERE tran_id = 'BH-0001'", [], 'settlement_rows_tran_id_index',
    ],

    // Section 10 (M09 Notifications, trust and support).
    'reminder dispatch job (every minute)' => [
        "SELECT * FROM scheduled_notifications WHERE status = 'pending' AND fire_at <= now() ORDER BY fire_at LIMIT 500", [],
        'scheduled_notifications_pending_fire_index',
    ],
    // message_logs is partitioned: the plan names each month's copy of message_logs_to_hash_created_index, which
    // PostgreSQL names <partition>_to_hash_created_at_idx.
    'SMS log: what was sent to a number (K6)' => [
        "SELECT * FROM message_logs WHERE to_hash = '\\x00'::bytea ORDER BY created_at DESC LIMIT 20", [],
        '_to_hash_created_at_idx on message_logs_',
    ],
    'complaints ops queue' => [
        "SELECT * FROM complaints WHERE status IN ('open','acknowledged','investigating','escalated') ORDER BY due_at LIMIT 50", [],
        'complaints_status_due_at_index',
    ],
    'my complaints' => [
        'SELECT * FROM complaints WHERE raised_by = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID], 'complaints_raised_by_index',
    ],
    'support inbox' => [
        "SELECT * FROM support_threads WHERE status = 'open' ORDER BY created_at LIMIT 50", [], 'support_threads_status_created_at_index',
    ],
    'messages in a support thread' => [
        'SELECT * FROM support_messages WHERE thread_id = ? ORDER BY sent_at', [INDEX_USE_ID], 'support_messages_thread_id_sent_at_index',
    ],
    'support tasks due (care calls, call-backs)' => [
        "SELECT * FROM support_tasks WHERE status IN ('open','in_progress') ORDER BY due_at LIMIT 50", [], 'support_tasks_status_due_at_index',
    ],
    'review approval queue' => [
        "SELECT * FROM reviews WHERE status = 'pending' ORDER BY created_at LIMIT 50", [], 'reviews_pending_index',
    ],
    // The plain upazila_id index (kept for later joins) answers the filter as well; the list index also gives the order.
    'emergency hospital list for the patient upazila (FR-NTF-08)' => [
        'SELECT * FROM hospitals WHERE rule_set_id = ? AND upazila_id = ? ORDER BY sort', [INDEX_USE_ID, INDEX_USE_ID],
        ['hospitals_upazila_list_index', 'hospitals_upazila_id_index'],
    ],
]);
