<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Calls\Models\RecordingAccessLog;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DutyShift;
use App\Modules\Doctors\Models\Speciality;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Models\Payment;
use App\Modules\Perks\Models\TokenLot;
use App\Modules\Services\Models\ServiceOrder;
use Illuminate\Support\Facades\DB;
use Tests\Support\IndexPlan;

/*
 * Each hot "Q:" query of spec/02 for the WP-03, WP-04 and WP-05 tables is served by the index built for it (plan-WP-03 and
 * plan-WP-04 and plan-WP-05 proof).
 * A missing or unusable index shows up as the expected index name missing from the plan (Tests\Support\IndexPlan).
 */

const INDEX_USE_ID = '0194b3a0-0000-7000-8000-0000000000aa';

it('serves each hot query with its own index', function (string $sql, array $bindings, string|array $index): void {
    if ($index === 'consent_records_current_index') {
        // Consents of other people. On an empty table whose indexes still have pages (a race test wrote rows and took them away)
        // every index costs the same, and one that only filters can win the draw (26 Dec 2026).
        ConsentRecord::factory()->count(40)->create();
    }
    if ($index === 'payments_timeout_index') {
        // Since plan-WP-13 a second index has the same condition (one open attempt per basket). With rows the right one is cheaper.
        Payment::factory()->count(40)->create();
    }
    if (is_string($index) && str_starts_with($index, 'recording_access_logs_')) {
        // Since plan-WP-25 a second index is sorted by the time alone (the end of the years). With rows, all of them ended, the right one is cheaper.
        RecordingAccessLog::factory()->count(40)->create(['started_at' => '2026-12-01 10:00+00', 'ended_at' => '2026-12-01 10:05+00']);
    }
    if ($index === 'service_orders_person_index') {
        // Since plan-WP-22 a second index is sorted by the time alone. With rows the one of the person is cheaper.
        ServiceOrder::factory()->count(40)->create();
    }
    if ($index === 'token_lots_fifo_index') {
        // Since plan-WP-14 a second index has the same condition (lots whose last day is over).
        IndexPlan::clean('token_lots');
        TokenLot::factory()->count(40)->create();
    }
    if ($index === 'doctor_earnings_doctor_index') {
        // Since plan-WP-19 a second index is sorted by the time alone. With the earnings of other doctors the one of the doctor is cheaper.
        IndexPlan::clean('doctor_earnings');
        DoctorEarning::factory()->count(40)->create();
    }
    $plan = IndexPlan::of($sql, $bindings);

    // Where spec/02 builds two indexes that both serve the query, either is right; which one the planner picks
    // depends on the table statistics left by earlier tests (verifier round 1: order-dependent failure).
    expect(collect((array) $index)->contains(fn (string $name): bool => str_contains($plan, $name)))
        ->toBeTrue("no expected index in the plan:\n{$plan}");
})->with([
    // plan-WP-16, "Every real query and its index" (the video call).
    'WP-16: rooms ended by us that the call server still holds' => [
        'SELECT id FROM call_sessions WHERE ended_at IS NOT NULL AND closed_at IS NULL ORDER BY ended_at LIMIT 200', [], 'call_sessions_unclosed_index',
    ],
    'WP-16: open questions whose clock has run out' => [
        'SELECT consult_id FROM call_sessions WHERE decide_until <= now() AND decided_at IS NULL ORDER BY decide_until LIMIT 200', [], 'call_sessions_decide_index',
    ],
    'WP-16: recordings that are not settled yet' => [
        "SELECT consult_id FROM recordings WHERE status IN ('recording','processing') AND created_at < now() ORDER BY created_at LIMIT 200", [], 'recordings_unsettled_index',
    ],
    'WP-16: pieces whose clear file may still lie somewhere' => [
        'SELECT id FROM recording_tracks WHERE clear_deleted_at IS NULL AND created_at < now() ORDER BY created_at LIMIT 200', [], 'recording_tracks_unclean_index',
    ],
    'WP-16: pictures whose time is over' => [
        'SELECT id FROM recordings WHERE deleted_at IS NULL AND video_retention_until <= now() ORDER BY video_retention_until LIMIT 100', [], 'recordings_video_retention_index',
    ],
    'WP-16: copies whose time is over' => [
        "SELECT id FROM recording_replays WHERE status <> 'expired' AND expires_at <= now() ORDER BY expires_at LIMIT 100", [], 'recording_replays_expiry_index',
    ],
    'WP-16: viewings that nobody ended' => [
        'SELECT id FROM recording_access_logs WHERE ended_at IS NULL AND started_at <= now() ORDER BY started_at LIMIT 200', [], 'recording_access_logs_open_index',
    ],
    'WP-16: the consults of one day, for the sample' => [
        "SELECT id, doctor_id FROM consults WHERE ended_at >= now() - interval '1 day' AND ended_at < now()", [], 'consults_ended_index',
    ],
    'WP-16: consults that wait for the office, the oldest first' => [
        'SELECT id FROM consults WHERE ended_at IS NOT NULL AND service_outcome IS NULL ORDER BY ended_at LIMIT 51', [], ['consults_no_outcome_index', 'consults_ended_index'],
    ],
    'WP-16: a hole in our look inside a judged time' => [
        'SELECT 1 FROM call_look_gaps WHERE call_session_id = ? AND started_at < now()', [INDEX_USE_ID], 'call_look_gaps_session_started_index',
    ],
    'WP-16: the chat of a consult' => [
        'SELECT id FROM call_messages WHERE consult_id = ? ORDER BY sent_at, id LIMIT 51', [INDEX_USE_ID], 'call_messages_consult_sent_index',
    ],
    'WP-16: invitations that wait for a number' => [
        "SELECT id FROM call_invites WHERE phone_hash = '\\x00'::bytea AND accepted_at IS NULL AND revoked_at IS NULL", [], ['call_invites_phone_open_index', 'call_invites_phone_hash_index'],
    ],
    'WP-16: every invitation to a number, taken or not, for the copy of the data and the deletion' => [
        'SELECT id FROM call_invites WHERE phone_hash = (SELECT u.phone_hash FROM users u WHERE u.id = ?)', [INDEX_USE_ID], 'call_invites_phone_hash_index',
    ],
    'WP-16: booked consults of any age that nobody could judge, the oldest first' => [
        "SELECT id FROM bookings WHERE status IN ('confirmed', 'assigned') AND scheduled_start BETWEEN '1970-01-01 00:00+00' AND now() ORDER BY scheduled_start, id LIMIT 51", [], 'bookings_before_call_index',
    ],
    'WP-16: the numbers of the line of a consult' => [
        'SELECT * FROM call_quality_stats WHERE consult_id = ? ORDER BY minute, id', [INDEX_USE_ID], 'consult_id_minute_idx',
    ],
    'WP-16: the calls of "a doctor now" of a day, for the office' => [
        "SELECT booking_id FROM queue_entries WHERE coalesce(assigned_at, entered_at) >= '2027-01-14 18:00+00' AND coalesce(assigned_at, entered_at) < '2027-01-15 18:00+00'",
        [], 'queue_entries_moment_index',
    ],
    'WP-16: the calls of a day, for the office' => [
        "SELECT * FROM bookings WHERE scheduled_start IS NOT NULL AND status NOT IN ('pending_payment', 'expired') AND scheduled_start >= '2027-01-14 18:00+00' AND scheduled_start < '2027-01-15 18:00+00' ORDER BY scheduled_start, id LIMIT 21",
        [], ['bookings_office_index', 'bookings_doctor_queue_index'],
    ],
    'WP-16: has this doctor been written down as a reader in this quarter of an hour' => [
        "SELECT 1 FROM access_logs WHERE person_id = ? AND occurred_at > now() - interval '15 minutes' AND user_id = ? AND basis = 'consult' AND subject_type = 'consults' AND subject_id = ?",
        [INDEX_USE_ID, INDEX_USE_ID, INDEX_USE_ID], 'person_id_occurred_at_idx',
    ],
    'WP-16: the papers of a consult in the record of its person' => [
        'SELECT * FROM vault_items WHERE consult_id = ? AND person_id = ? AND file_id IN (?)', [INDEX_USE_ID, INDEX_USE_ID, INDEX_USE_ID], ['vault_items_person_index', 'vault_items_file_id'],
    ],
    // plan-WP-12, "Every real query and its index".
    'WP-12 Q2: my consults, newest first' => [
        'SELECT * FROM bookings WHERE person_id = ? ORDER BY created_at DESC, id DESC LIMIT 21', [INDEX_USE_ID], 'bookings_newest_index',
    ],
    'WP-12 Q3: unpaid bookings whose time is over' => [
        "SELECT id FROM bookings WHERE status = 'pending_payment' AND pay_by < now() ORDER BY pay_by LIMIT 200", [], 'bookings_pay_by_index',
    ],
    'WP-12 Q5: taken times that no longer fit the plan' => [
        "SELECT id FROM slots WHERE status IN ('held','booked') AND release_to <> 'open' AND starts_at > now() ORDER BY starts_at LIMIT 200", [], 'slots_unkept_index',
    ],
    'WP-12 Q9: the office list, newest time first' => [
        'SELECT id FROM bookings WHERE scheduled_start IS NOT NULL ORDER BY scheduled_start DESC, id DESC LIMIT 51', [], 'bookings_office_index',
    ],
    'WP-12 Q10: bookings to look at for a no-show' => [
        "SELECT id FROM bookings WHERE status = 'confirmed' AND scheduled_start < now() ORDER BY scheduled_start LIMIT 200", [], ['bookings_noshow_index', 'bookings_office_index'],
    ],
    'WP-12: what is owed back and not settled' => [
        'SELECT id FROM bookings WHERE refund_decided_at IS NOT NULL AND refund_settled_at IS NULL ORDER BY refund_decided_at LIMIT 200', [], 'bookings_refund_due_index',
    ],
    'WP-12c: open referrals whose days are over' => [
        "SELECT id FROM referrals WHERE status IN ('proposed','patient_consented') AND expires_at <= now() ORDER BY expires_at LIMIT 200", [], 'referrals_open_expiry_index',
    ],
    'WP-07: staff logins without a phone number, once a day' => [
        "SELECT u.id FROM users u WHERE u.account_kind = 'staff' AND u.status = 'active' AND u.phone_hash IS NULL
            AND EXISTS (SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id AND ur.revoked_at IS NULL AND r.account_kind = 'staff')
          ORDER BY u.id", [], 'users_staff_without_number_index',
    ],
    // plan-WP-13, "Every real query and its index".
    'WP-13 Q2: payments to ask the bank about' => [
        'SELECT id FROM payments WHERE next_check_at <= now() ORDER BY next_check_at LIMIT 100', [], 'payments_next_check_at_index',
    ],
    'WP-13 Q2: refunds to ask the bank about' => [
        'SELECT id FROM refunds WHERE next_check_at <= now() ORDER BY next_check_at LIMIT 100', [], 'refunds_next_check_at_index',
    ],
    'WP-13 Q3: the open attempt of a basket' => [
        "SELECT * FROM payments WHERE checkout_id = ? AND status IN ('initiated','pending')", [INDEX_USE_ID],
        ['payments_one_open_attempt_unique', 'payments_checkout_id_index'],
    ],
    'WP-13 Q6: my payments, newest first' => [
        'SELECT * FROM checkouts WHERE payer_user_id = ? ORDER BY created_at DESC, id DESC LIMIT 21', [INDEX_USE_ID], 'checkouts_payer_created_index',
    ],
    'WP-13 Q9: held payments' => [
        "SELECT * FROM payments WHERE status = 'on_hold' ORDER BY created_at LIMIT 51", [], 'payments_on_hold_index',
    ],
    'WP-13 Q10: earnings to release' => [
        'SELECT id FROM doctor_earnings WHERE released_at IS NULL AND release_at <= now() ORDER BY release_at LIMIT 200', [], 'doctor_earnings_release_index',
    ],
    'WP-13 Q11: earnings of a doctor' => [
        'SELECT * FROM doctor_earnings WHERE doctor_id = ? ORDER BY earned_at DESC, id DESC LIMIT 21', [INDEX_USE_ID], 'doctor_earnings_doctor_index',
    ],
    'WP-13 Q12: paid payments of some days' => [
        "SELECT id FROM payments WHERE status IN ('paid','partially_refunded','refunded') AND paid_at >= now() - interval '1 day' ORDER BY paid_at", [], 'payments_paid_at_index',
    ],
    'WP-13 Q13: papers without a PDF' => [
        'SELECT id FROM invoices WHERE pdf_file_id IS NULL AND issued_at < now() ORDER BY issued_at LIMIT 100', [], 'invoices_without_pdf_index',
    ],
    'WP-13 Q14: open differences' => [
        "SELECT * FROM money_differences WHERE status = 'open' ORDER BY found_at LIMIT 51", [], 'money_differences_open_index',
    ],
    'WP-13 Q15: baskets past their end' => [
        "SELECT id FROM checkouts WHERE status IN ('open','awaiting_payment') AND expires_at < now() ORDER BY expires_at LIMIT 200", [], 'checkouts_expires_at_index',
    ],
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
    'patients of the instant queue who were given a doctor long ago (plan-WP-12 decision 41)' => [
        "SELECT * FROM queue_entries WHERE status = 'assigned' AND assigned_at < now() ORDER BY assigned_at LIMIT 50",
        [], 'queue_entries_assigned_index',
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
    // WP-18, migration 018000. The UNIQUE of the session and the page also starts a page's own row, so only the item
    // queries name one index each.
    'the pages of one item, in order' => [
        'SELECT * FROM vault_item_pages WHERE vault_item_id = ? ORDER BY page_no', [INDEX_USE_ID], 'vault_item_pages_item_index',
    ],
    'page counts of the items of one list page' => [
        'SELECT vault_item_id, count(*) FROM vault_item_pages WHERE vault_item_id IN (?, ?) GROUP BY vault_item_id',
        [INDEX_USE_ID, INDEX_USE_ID], 'vault_item_pages_item_index',
    ],
    'the pages of one upload, in order' => [
        'SELECT * FROM vault_item_pages WHERE upload_session_id = ? ORDER BY page_no', [INDEX_USE_ID],
        'vault_item_pages_upload_session_id_page_no_unique',
    ],
    'the item a page file belongs to, when it is served' => [
        'SELECT * FROM vault_item_pages WHERE file_id = ?', [INDEX_USE_ID], 'vault_item_pages_file_id_unique',
    ],
    'the item an original PDF belongs to, when it is served' => [
        'SELECT * FROM vault_items WHERE original_file_id = ?', [INDEX_USE_ID], 'vault_items_original_file_id_unique',
    ],
    'deleted uploads whose files still live' => [
        "SELECT * FROM vault_items WHERE status = 'deleted' AND source = 'upload' AND purged_at IS NULL ORDER BY deleted_at LIMIT 300", [],
        'vault_items_purge_index',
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
        "SELECT * FROM settlement_rows WHERE tran_id = 'BH-0001'", [], ['settlement_rows_tran_id_index', 'settlement_rows_once_unique'],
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

    // WP-05, spec/02 section 11 (M10 Doctor portal).
    'doctor-reviewed chat inbox (FR-AIP-06)' => [
        "SELECT * FROM doctor_chats WHERE status IN ('waiting','assigned') ORDER BY sla_due_at LIMIT 50", [], 'doctor_chats_inbox_index',
    ],
    "a doctor's own chats" => [
        "SELECT * FROM doctor_chats WHERE assigned_doctor_id = ? AND status = 'assigned'", [INDEX_USE_ID], 'doctor_chats_assigned_doctor_status_index',
    ],
    "a patient's chats" => [
        'SELECT * FROM doctor_chats WHERE person_id = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID], 'doctor_chats_person_index',
    ],
    "a chat's messages in order" => [
        'SELECT * FROM doctor_chat_messages WHERE chat_id = ? ORDER BY sent_at', [INDEX_USE_ID], 'doctor_chat_messages_chat_sent_index',
    ],
    // The one-pending UNIQUE has the same predicate, so it serves the filter too.
    'intervention lapse job (CR-08)' => [
        "SELECT * FROM booking_interventions WHERE patient_decision = 'pending' AND decision_due_at < now()", [],
        ['booking_interventions_lapse_index', 'booking_interventions_one_pending_unique'],
    ],

    // WP-05, section 12 (M11 Admin).
    'blog list' => [
        "SELECT * FROM cms_entries WHERE kind = 'post' AND status = 'published' ORDER BY published_at DESC LIMIT 20", [],
        'cms_entries_kind_status_published_index',
    ],
    'incident board' => [
        "SELECT * FROM incidents WHERE status = 'open' ORDER BY severity", [], 'incidents_status_severity_index',
    ],
    'the list of incidents' => [
        'SELECT * FROM incidents ORDER BY created_at DESC, id DESC LIMIT 25', [], 'incidents_created_index',
    ],
    'the incidents of the shifts of a supervisor' => [
        'SELECT * FROM incidents WHERE duty_shift_id = ? ORDER BY created_at DESC, id DESC LIMIT 25', [INDEX_USE_ID], 'incidents_duty_shift_index',
    ],
    'the last line of an incident' => [
        'SELECT * FROM incident_events WHERE incident_id = ? ORDER BY seq DESC LIMIT 1', [INDEX_USE_ID], 'incident_events_incident_seq_index',
    ],
    "an incident's timeline" => [
        'SELECT * FROM incident_events WHERE incident_id = ? ORDER BY at', [INDEX_USE_ID], 'incident_events_incident_at_index',
    ],
    'recording request queue' => [
        "SELECT * FROM recording_requests WHERE status = 'requested' ORDER BY created_at LIMIT 50", [], 'recording_requests_status_created_index',
    ],
    "a reviewer's open sample" => [
        "SELECT * FROM quality_reviews WHERE reviewer_id = ? AND status = 'assigned'", [INDEX_USE_ID], 'quality_reviews_reviewer_status_index',
    ],

    // WP-05, section 13 (M12 AI).
    'transcript view (FR-AID-02)' => [
        'SELECT * FROM transcript_segments WHERE consult_id = ? ORDER BY start_ms', [INDEX_USE_ID], 'transcript_segments_consult_start_index',
    ],
    "the AI worker's open jobs" => [
        "SELECT * FROM ai_jobs WHERE status IN ('queued','running') ORDER BY created_at LIMIT 10", [], 'ai_jobs_open_index',
    ],
    "a consult's drafts by kind" => [
        "SELECT * FROM ai_drafts WHERE consult_id = ? AND kind = 'soap'", [INDEX_USE_ID], 'ai_drafts_consult_kind_index',
    ],
    'my helper chats, newest first' => [
        'SELECT * FROM ai_chat_sessions WHERE user_id = ? ORDER BY last_message_at DESC LIMIT 20', [INDEX_USE_ID],
        'ai_chat_sessions_user_last_message_index',
    ],
    "a helper session's messages" => [
        'SELECT * FROM ai_chat_messages WHERE session_id = ? ORDER BY sent_at', [INDEX_USE_ID], 'ai_chat_messages_session_sent_index',
    ],

    // WP-05, section 14 (M13 Services).
    'partners serving my upazila (FR-SVC-05)' => [
        'SELECT * FROM partners WHERE areas_served @> ARRAY[?::uuid]', [INDEX_USE_ID], 'partners_areas_served_index',
    ],
    'partners of a kind' => [
        "SELECT * FROM partners WHERE kind = 'lab' AND status = 'active'", [], 'partners_kind_status_index',
    ],
    "a partner's price list" => [
        'SELECT * FROM partner_services WHERE partner_id = ?', [INDEX_USE_ID], 'partner_services_partner_code_unique',
    ],
    'partner order queue, own orders only' => [
        "SELECT * FROM service_orders WHERE partner_id = ? AND status = 'requested' AND sent_at IS NOT NULL ORDER BY sent_at DESC, id DESC LIMIT 20", [INDEX_USE_ID],
        'service_orders_partner_queue_index',
    ],
    'partner orders nobody has answered (plan-WP-22 decision 14)' => [
        "SELECT id FROM service_orders WHERE status = 'requested' AND sent_at IS NOT NULL AND sent_at < now() ORDER BY sent_at LIMIT 100", [], 'service_orders_waiting_index',
    ],
    'partner orders whose time to pay is over' => [
        "SELECT id FROM service_orders WHERE status = 'requested' AND checkout_id IS NULL AND pay_by IS NOT NULL AND pay_by < now() ORDER BY pay_by LIMIT 100", [], 'service_orders_pay_by_index',
    ],
    'money of partner orders that is decided and not sent' => [
        'SELECT id FROM service_orders WHERE refund_bp IS NOT NULL AND refund_settled_at IS NULL ORDER BY refund_decided_at LIMIT 100', [], 'service_orders_refund_open_index',
    ],
    'partner orders, newest first, for the office' => [
        'SELECT * FROM service_orders ORDER BY created_at DESC, id DESC LIMIT 20', [], 'service_orders_created_index',
    ],
    'parcels our office has to phone about (plan-WP-22 decision 6)' => [
        'SELECT count(*) FROM service_orders WHERE call_due_at IS NOT NULL', [], 'service_orders_call_index',
    ],
    'orders of one version of a prescription (plan-WP-22 decisions 6 and 7)' => [
        "SELECT id FROM service_orders WHERE prescription_version_id = ? AND status = 'completed'", [INDEX_USE_ID], 'service_orders_paper_index',
    ],
    'my orders' => [
        'SELECT * FROM service_orders WHERE person_id = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID], 'service_orders_person_index',
    ],
    // PostgreSQL 18 can also skip-scan the partner queue index on status.
    'admin order tracking' => [
        "SELECT * FROM service_orders WHERE status = 'requested'", [], ['service_orders_status_index', 'service_orders_partner_queue_index', 'service_orders_waiting_index', 'service_orders_pay_by_index'],
    ],
    'my claims' => [
        'SELECT * FROM insurance_claims WHERE person_id = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID], 'insurance_claims_person_index',
    ],

    // WP-05, section 15 (M14 Perks).
    'Bionic link by phone (FR-BNC-02)' => [
        "SELECT * FROM bionic_customers WHERE phone_hash = '\\x00'::bytea", [], 'bionic_customers_phone_hash_index',
    ],
    // On a near-empty table the planner may answer from any index holding one of the two columns (PostgreSQL 18
    // skip scan included); every one of them serves the query (repo CLAUDE.md: accept every index that serves).
    'coupon per-user limit' => [
        'SELECT count(*) FROM coupon_redemptions WHERE coupon_id = ? AND user_id = ?', [INDEX_USE_ID, INDEX_USE_ID],
        ['coupon_redemptions_coupon_user_index', 'coupon_redemptions_coupon_checkout_unique', 'coupon_redemptions_user_id_index',
            'coupon_redemptions_checkout_index'],
    ],
    'FIFO token spend (FR-PAY-12)' => [
        'SELECT * FROM token_lots WHERE user_id = ? AND remaining > 0 ORDER BY expires_at', [INDEX_USE_ID], 'token_lots_fifo_index',
    ],
    'token expiry job' => [
        'SELECT * FROM token_lots WHERE remaining > 0 AND expires_at <= now()', [], 'token_lots_due_index',
    ],
    'earn rule match (CR-09)' => [
        "SELECT * FROM token_earn_rules WHERE transaction_type = 'consult' AND is_active ORDER BY priority DESC", [],
        'token_earn_rules_match_index',
    ],
    'admin tier report' => [
        'SELECT count(*) FROM loyalty_status WHERE tier_id = ?', [INDEX_USE_ID], 'loyalty_status_tier_id_index',
    ],

    // WP-05, sections 16 and 17 (M15, M16 Health videos).
    // The plain topic index serves the topic filter too; the list index also gives the order.
    'patient topic list (CR-11)' => [
        "SELECT * FROM health_videos WHERE status = 'published' AND topic_id = ? AND language = 'bn' ORDER BY published_at DESC LIMIT 20",
        [INDEX_USE_ID], ['health_videos_status_topic_language_published_index', 'health_videos_topic_id_index', 'health_videos_list_index'],
    ],
    'doctor My videos' => [
        'SELECT * FROM health_videos WHERE doctor_id = ? ORDER BY created_at DESC LIMIT 20', [INDEX_USE_ID],
        // In an empty table the list of all videos costs the same. With rows: Wp23VideoSchemaTest.
        ['health_videos_doctor_created_index', 'health_videos_library_index'],
    ],
    // The topic list index leads with status, so it serves the filter too.
    'admin video review queue' => [
        "SELECT * FROM health_videos WHERE status = 'in_review' ORDER BY submitted_at LIMIT 50", [],
        ['health_videos_review_queue_index', 'health_videos_status_topic_language_published_index'],
    ],
    // plan-WP-23: the search compares one normal form, so the index stands on that form.
    'video search by title (trigram)' => [
        "SELECT * FROM health_videos WHERE normalize(title, NFC) ILIKE normalize('%diabetes%', NFC)", [], 'health_videos_title_nfc_trgm_index',
    ],
    'patient list of all topics, newest first' => [
        "SELECT * FROM health_videos WHERE status = 'published' AND language = 'bn' ORDER BY published_at DESC, id DESC LIMIT 20", [], 'health_videos_list_index',
    ],
    'library of the staff, newest first' => [
        'SELECT * FROM health_videos ORDER BY created_at DESC, id DESC LIMIT 20', [], 'health_videos_library_index',
    ],
    'library of the staff with a filter' => [
        "SELECT * FROM health_videos WHERE publisher_type = 'company' ORDER BY created_at DESC, id DESC LIMIT 20", [], 'health_videos_library_index',
    ],
    'videos nobody touched for long' => [
        "SELECT id FROM health_videos WHERE status NOT IN ('published','in_review') AND updated_at < now() - interval '90 days' ORDER BY updated_at LIMIT 200",
        [], 'health_videos_unused_index',
    ],
    'films that show a person and are not removed yet' => [
        'SELECT id FROM health_videos WHERE person_shown_at IS NOT NULL AND files_removed_at IS NULL ORDER BY id LIMIT 100', [], 'health_videos_person_shown_index',
    ],
    'videos of a person that are not sent yet' => [
        "SELECT count(*) FROM health_videos WHERE uploaded_by = ? AND status IN ('draft','processing','ready','failed')", [INDEX_USE_ID],
        ['health_videos_uploaded_by_index', 'health_videos_unused_index', 'health_videos_status_topic_language_published_index'],
    ],
    'uploads whose time is over' => [
        "SELECT id FROM health_video_uploads WHERE status = 'open' AND expires_at < now() ORDER BY expires_at LIMIT 200", [], 'health_video_uploads_open_end_index',
    ],
    'uploads of a person in a month' => [
        "SELECT count(*) FROM health_video_uploads WHERE user_id = ? AND created_at >= now() - interval '1 month'", [INDEX_USE_ID], 'health_video_uploads_user_created_index',
    ],
    'the upload of a video that is under way' => [
        "SELECT * FROM health_video_uploads WHERE video_id = ? AND status IN ('open','complete')", [INDEX_USE_ID],
        ['health_video_uploads_one_under_way_unique', 'health_video_uploads_video_id_index'],
    ],
    'the pieces that arrived' => [
        'SELECT number, size_bytes, sha256 FROM health_video_upload_pieces WHERE upload_id = ? ORDER BY number', [INDEX_USE_ID], 'health_video_upload_pieces_pkey',
    ],
    'the run that waits longest' => [
        "SELECT * FROM health_video_runs WHERE status = 'waiting' ORDER BY created_at, id LIMIT 1", [], 'health_video_runs_waiting_index',
    ],
    'the newest run of a video' => [
        'SELECT * FROM health_video_runs WHERE video_id = ? ORDER BY created_at DESC LIMIT 1', [INDEX_USE_ID], 'health_video_runs_video_created_index',
    ],
    'the rounds of an approval, newest first' => [
        'SELECT * FROM health_video_reviews WHERE video_id = ? ORDER BY decided_at DESC, id DESC', [INDEX_USE_ID], 'health_video_reviews_video_decided_index',
    ],
    'video reports queue' => [
        "SELECT * FROM health_video_reports WHERE status = 'open' ORDER BY created_at LIMIT 50", [], 'health_video_reports_status_created_index',
    ],
    'open reports of the videos on one page (AD-70)' => [
        "SELECT id, video_id, reason, created_at FROM health_video_reports WHERE video_id = ANY(?::uuid[]) AND status = 'open'", ['{'.INDEX_USE_ID.'}'],
        ['health_video_reports_video_id_index', 'health_video_reports_status_created_index', 'health_video_reports_one_open_unique'],
    ],
    'the films kept long enough after the publication (the night job)' => [
        "SELECT id FROM health_videos WHERE status = 'published' AND source_removed_at IS NULL AND published_at < now() - interval '90 days' ORDER BY published_at LIMIT 200",
        [], 'health_videos_source_due_index',
    ],
    'the views of one video, a day at a time' => [
        "SELECT sum(value) FROM daily_metrics WHERE metric = 'video_plays' AND dimension = ?", [INDEX_USE_ID], 'daily_metrics_video_plays_index',
    ],

    // plan-WP-11: doctors.
    'application queue, oldest first (AD-10)' => [
        "SELECT * FROM doctors WHERE status IN ('applied','under_review') ORDER BY submitted_at LIMIT 50", [], 'doctors_application_queue_index',
    ],
    'profile changes waiting for a reviewer (AD-10)' => [
        'SELECT * FROM doctors WHERE pending_submitted_at IS NOT NULL ORDER BY pending_submitted_at LIMIT 50', [], 'doctors_pending_profile_index',
    ],
    'rejected applications the night job may wipe' => [
        "SELECT id FROM doctors WHERE status = 'rejected' AND erased_at IS NULL ORDER BY id LIMIT 100", [], 'doctors_rejected_to_wipe_index',
    ],
    'who already works under this BMDC number' => [
        "SELECT id FROM doctors WHERE bmdc_number_key = 'A12345' AND status IN ('approved','suspended')", [], 'doctors_bmdc_number_key_unique',
    ],
    'the newest rejection of an application' => [
        'SELECT * FROM doctor_status_history WHERE doctor_id = ? ORDER BY changed_at DESC LIMIT 1', [INDEX_USE_ID], 'doctor_status_history_doctor_id_changed_at_index',
    ],
    'the newest consent of a doctor' => [
        'SELECT * FROM doctor_consent_records WHERE doctor_id = ? ORDER BY recorded_at DESC LIMIT 1', [INDEX_USE_ID], 'doctor_consent_records_current_index',
    ],
    'documents and renewals waiting' => [
        "SELECT * FROM doctor_credentials WHERE status = 'pending' ORDER BY created_at LIMIT 50", [], 'doctor_credentials_pending_index',
    ],
    'the pages of a credential' => [
        'SELECT * FROM doctor_credential_files WHERE credential_id = ? ORDER BY sort', [INDEX_USE_ID], 'doctor_credential_files_credential_id_sort_unique',
    ],
    'the fee offers of a doctor' => [
        'SELECT * FROM doctor_fee_offers WHERE doctor_id = ? ORDER BY created_at DESC LIMIT 50', [INDEX_USE_ID], 'doctor_fee_offers_doctor_created_index',
    ],
    'fee offers waiting for an answer' => [
        "SELECT * FROM doctor_fee_offers WHERE status = 'open' ORDER BY created_at LIMIT 50", [], 'doctor_fee_offers_open_queue_index',
    ],
    'the exceptions of a doctor that have not ended' => [
        'SELECT * FROM schedule_exceptions WHERE doctor_id = ? AND ends_at > now() ORDER BY ends_at', [INDEX_USE_ID], 'schedule_exceptions_doctor_ends_index',
    ],
    'the times of a doctor that patients hold' => [
        "SELECT * FROM slots WHERE doctor_id = ? AND status IN ('held','booked') AND starts_at >= now() ORDER BY starts_at", [INDEX_USE_ID], 'slots_taken_index',
    ],
    'old free slots to prune' => [
        "SELECT id FROM slots WHERE status IN ('open','blocked','void') AND ends_at < now() ORDER BY ends_at LIMIT 1000", [], 'slots_prune_index',
    ],
    'live shifts' => [
        "SELECT * FROM duty_shifts WHERE published_at IS NOT NULL AND status IN ('planned','active') AND starts_at <= now() ORDER BY starts_at", [], 'duty_shifts_live_index',
    ],
    'the duty history of a seat' => [
        'SELECT * FROM duty_status_events WHERE duty_shift_member_id = ? ORDER BY changed_at', [INDEX_USE_ID], 'duty_status_events_duty_shift_member_id_changed_at_index',
    ],
    'the open request of a seat' => [
        "SELECT * FROM duty_shift_swap_requests WHERE duty_shift_member_id = ? AND status = 'open'", [INDEX_USE_ID], 'duty_shift_swap_requests_one_open_unique',
    ],
]);

it('still shows the slot index when the table holds pages and no rows', function (): void {
    // What a race test leaves behind in a worker's database: rows written and deleted, so the table and its indexes
    // keep their pages. On such a table the overlap guard (a GiST index; it needs a Sort for the ORDER BY) cost a
    // hair less than slots_open_index, and the plan changed with the order of the tests (CI on 17 Dec 2026).
    $doctor = Doctor::factory()->create();
    DB::statement(
        "INSERT INTO slots (doctor_id, speciality_id, starts_at, ends_at, modes, status)
         SELECT ?, ?, now() + make_interval(hours => g), now() + make_interval(hours => g, mins => 15), ARRAY['video'], 'open'
         FROM generate_series(1, 3000) g",
        [$doctor->id, Speciality::factory()->create()->id],
    );
    DB::statement('DELETE FROM slots');

    $plan = IndexPlan::of(
        "SELECT * FROM slots WHERE doctor_id = ? AND status = 'open' AND starts_at > now() ORDER BY starts_at LIMIT 1",
        [INDEX_USE_ID],
    );

    expect($plan)->toContain('slots_open_index');
});

it('finds what a doctor is still owed without reading what was released long ago (plan-WP-13 decision 41)', function (): void {
    IndexPlan::clean('doctor_earnings');
    // 1,600 earnings of 40 doctors; one in twenty is not released yet.
    Doctor::factory()->count(40)->create();
    DutyShift::factory()->count(40)->create(['created_by' => User::factory()->kind('staff')->create()->id]);
    DB::statement("INSERT INTO doctor_earnings (doctor_id, kind, duty_shift_id, share_taka, earned_at, released_at)
        SELECT d.id, 'shift', s.id, 0, now(), CASE WHEN row_number() OVER () % 20 = 0 THEN NULL ELSE now() END FROM doctors d CROSS JOIN duty_shifts s");
    $doctorId = (string) DB::table('doctor_earnings')->whereNull('released_at')->value('doctor_id');

    $one = IndexPlan::of('SELECT sum(share_taka - clawed_back_taka) FROM doctor_earnings WHERE doctor_id = ? AND released_at IS NULL', [$doctorId]);
    $all = IndexPlan::of('SELECT doctor_id, sum(share_taka - clawed_back_taka) FROM doctor_earnings WHERE released_at IS NULL GROUP BY doctor_id');

    expect($one)->toContain('doctor_earnings_not_released_index')->not->toContain('Filter')
        ->and($all)->toContain('doctor_earnings_not_released_index')->not->toContain('Filter');
});

it('finds the paid payments the night has not compared yet without reading the compared ones (plan-WP-13 decision 41)', function (): void {
    IndexPlan::clean('payments');
    // 2,000 paid payments; one in a hundred is not compared yet.
    DB::statement("INSERT INTO payments (checkout_id, amount_taka, currency, gateway, tran_id, status, paid_at, late_after_hold, unused_reason, session_key, compared_at)
        SELECT ?, 500, 'BDT', 'sslcommerz', 'TRN-NIGHT-' || g, 'paid', now() - make_interval(mins => g), true, 'too_late', 'S' || g, CASE WHEN g % 100 = 0 THEN NULL ELSE now() END
        FROM generate_series(1, 2000) g", [Checkout::factory()->create(['status' => 'expired'])->id]);

    // The night keeps its place as one id, and the ids stand in the order of time.
    $plan = IndexPlan::of("SELECT id FROM payments WHERE compared_at IS NULL AND session_key IS NOT NULL
        AND status IN ('paid','partially_refunded','refunded') AND id > ? ORDER BY id LIMIT 200", [INDEX_USE_ID]);

    // Red once on GitHub (30 Dec 2026): the primary key was taken although the statistics were right (20 rows). In a trial with up to 20,000
    // rows left behind the partial index won every time, so the next red one says how the indexes stood.
    expect(str_contains($plan, 'payments_not_compared_index') && ! str_contains($plan, 'Filter'))->toBeTrue("{$plan}\n".IndexPlan::indexesOf('payments'));
});

it('cleans an index of what rolled back tests left behind', function (): void {
    // The rows have to be gone for everybody: a savepoint that is rolled back, as the end of a test is.
    DB::beginTransaction();
    $checkoutId = Checkout::factory()->create(['status' => 'expired'])->id;
    DB::statement("INSERT INTO payments (checkout_id, amount_taka, currency, gateway, tran_id, status, paid_at, late_after_hold, unused_reason, session_key)
        SELECT ?, 500, 'BDT', 'sslcommerz', 'TRN-GONE-' || g, 'paid', now(), true, 'too_late', 'G' || g FROM generate_series(1, 5000) g", [$checkoutId]);
    DB::rollBack();
    $pages = static fn (): int => (int) DB::scalar("SELECT pg_relation_size('payments_not_compared_index') / 8192");
    expect($pages())->toBeGreaterThan(20);

    IndexPlan::clean('payments');

    expect($pages())->toBeLessThan(5);
});
