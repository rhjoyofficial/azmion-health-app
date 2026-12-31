<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * The live schema against the spec text itself (plan-WP-03 step 3). `tests/Schema/spec02-columns.json` is written
 * by `python scripts/spec-columns.py` from spec/02 sections 2 to 17 (M01 to M16; WP-05 added 11 to 17); never edit it
 * by hand, rerun the script (`--check` in scripts/check.ps1 and CI fails when it drifts from the spec text). Every spec
 * column must exist with the spec type and NULL rule; every extra column must be a common column (id, created_at,
 * updated_at) or a named departure below. The kit tables built by WP-02 are not in the file (their own tests).
 */

/**
 * Extra columns the spec does not list, each with the plan decision that allows it.
 *
 * @var array<string, array<string, string>>
 */
const SPEC_COLUMN_DEPARTURES = [
    // plan-WP-07: the durable PIN lock (decision 12). The starter-kit sign-in columns (WP-03 D6) are gone.
    // plan-WP-08: which display choices the person saved (decision 10).
    'users' => [
        'pin_locked_until' => 'WP-07 12', 'pin_reset_required' => 'WP-07 12', 'pin_changed_at' => 'WP-07 12', 'pin_reset_at' => 'WP-07 12',
        'ui_chosen' => 'WP-08 10',
        // Review RW8D2, H-1: the number whose link locked the account.
        'frozen_phone_hash' => 'WP-08 37',
    ],
    // plan-WP-08: the holder member row as the single truth of a group (decision 12).
    'family_groups' => ['holder_member_id' => 'WP-08 12'],
    // plan-WP-08: a caregiver link's end date and who ended it (decisions 21, 22).
    'caregiver_links' => ['valid_until' => 'WP-08 21', 'ended_by' => 'WP-08 22'],
    // plan-WP-08: where a grant came from and the caregiver link it belongs to (decisions 17, 21).
    'access_grants' => ['source' => 'WP-08 17', 'caregiver_link_id' => 'WP-08 21'],
    // plan-WP-08: a request the staff opened for the person, not the person (decision 29).
    // The days between the accept of a deletion and the erasure (decisions 33 and 51).
    'data_rights_requests' => [
        'origin' => 'WP-08 29', 'accepted_by' => 'WP-08 33', 'switched_off_at' => 'WP-08 33', 'erase_after' => 'WP-08 33',
        'last_notice_at' => 'WP-08 51', 'last_notice_to' => 'WP-08 51', 'stopped_at' => 'WP-08 51', 'stopped_by' => 'WP-08 51',
    ],
    // plan-WP-08: the download limit of an export (decision 30).
    // plan-WP-24, migration 024010: the shape of the file, the moment it speaks of, why it failed, and one running order for one question (11).
    'export_jobs' => ['download_count' => 'WP-08 30', 'format' => 'WP-24 11', 'as_of' => 'WP-24 8', 'failed_reason' => 'WP-24 8', 'params_hash' => 'WP-24 11'],
    // plan-WP-08: the support-checked number move with two people (decision 37).
    'phone_change_requests' => [
        'new_phone_enc' => 'WP-08 37', 'approved_by' => 'WP-08 37', 'approved_at' => 'WP-08 37', 'name_matched' => 'WP-08 37',
        'birth_date_matched' => 'WP-08 37', 'objected_at' => 'WP-08 37',
        // Review RW8D2: the two calls of a check (H-3), the time the owner was warned (M-2),
        // the time staff refused it (M-1).
        'face_matched' => 'WP-08 37', 'old_number_answer' => 'WP-08 37', 'owner_warned_at' => 'WP-08 37',
        'refused_at' => 'WP-08 37',
        // The time of the check, which an approval names (L-7).
        'checked_at' => 'WP-08 37',
        // The wait the request was opened with (L-6).
        'wait_hours' => 'WP-08 37',
        // The way back after a wrong move (H-1).
        'returns' => 'WP-08 37',
        // Second tries, other claims on the account, other accounts claimed for the number (M-4, L-1).
        'tries' => 'WP-08 37', 'other_claims' => 'WP-08 37', 'other_accounts' => 'WP-08 37',
    ],
    // plan-WP-18, migration 018000: how many pages were announced (H5), the kept original PDF (CR-30), the moment a deleted
    // upload lost its files (decision 19).
    // plan-WP-22, migration 022000: an upload of a lab hangs on its order (15), a report that was withdrawn (17).
    'upload_sessions' => ['page_count' => 'WP-18 9', 'from_pdf' => 'WP-18 9', 'original_file_id' => 'WP-18 7', 'service_order_id' => 'WP-22 15'],
    'vault_items' => ['original_file_id' => 'WP-18 7', 'purged_at' => 'WP-18 19', 'withdrawn_at' => 'WP-22 17', 'withdrawn_reason' => 'WP-22 17'],
    // plan-WP-22, migration 022000: price and border of the partner (2, 3), where and when, the steps, our share (20), what goes back
    // (21, 23), who comes to the door, and when the partner no longer sees the contact (12).
    'service_orders' => [
        'priced_at' => 'WP-22 2', 'sent_at' => 'WP-22 10', 'pay_by' => 'WP-22 2', 'upazila_id' => 'WP-22 2', 'wanted_from' => 'WP-22 2', 'wanted_to' => 'WP-22 2',
        'step' => 'WP-22 2', 'commission_bp' => 'WP-22 20', 'partner_share_taka' => 'WP-22 19', 'partner_back_taka' => 'WP-22 21', 'refund_bp' => 'WP-22 23',
        'refund_reason' => 'WP-22 23', 'refund_decided_at' => 'WP-22 23', 'refund_settled_at' => 'WP-22 23', 'visitor_name_enc' => 'WP-22 2',
        'visitor_phone_enc' => 'WP-22 2', 'contact_hidden_at' => 'WP-22 12',
        // Migration 022010: a parcel our office has to phone about.
        'call_due_at' => 'WP-22 6',
    ],
    // Migration 022010: what a pharmacy has, and how many pieces.
    'service_order_items' => ['prescription_item_id' => 'WP-22 4', 'is_available' => 'WP-22 4', 'pieces' => 'WP-22 3'],
    'service_order_events' => ['step' => 'WP-22 2'],
    'partners' => ['commission_bp' => 'WP-22 20'],
    // plan-WP-18, 18b: what the danger check answered and which alert a value joined; who took an alert first, who answered, whom it reached.
    'observations' => ['deleted_at' => 'WP-18 26', 'danger_check' => 'WP-18 25', 'folded_into_alert_id' => 'WP-18 28'],
    // plan-WP-19 decision 23: what the reviewer wrote.
    'emergency_accesses' => ['review_note_enc' => 'WP-19 23'],
    // plan-WP-24, migration 024015: whose shift, which complaint and which emergency access it came from; the order of the lines.
    'incidents' => ['duty_shift_id' => 'WP-24 16', 'complaint_id' => 'WP-24 15', 'emergency_access_id' => 'WP-24 15'],
    'incident_events' => ['seq' => 'WP-24 16', 'from_severity' => 'WP-24 16', 'to_severity' => 'WP-24 16'],
    'critical_alerts' => [
        'acknowledged_by' => 'WP-18 33', 'outcome_at' => 'WP-18 34', 'outcome_by' => 'WP-18 34', 'earlier_outcomes_enc' => 'WP-18 34',
        'patient_sms_at' => 'WP-18 36', 'nobody_told_at' => 'WP-18 35',
    ],
    // plan-WP-07: TOTP enrolment and replay protection (decision 13), the admin-opened enrolment window (R7).
    'user_two_factor' => [
        'pending_secret_enc' => 'WP-07 13', 'totp_last_step' => 'WP-07 13', 'confirmed_at' => 'WP-07 13',
        'enrol_until' => 'WP-07 R7', 'enrol_opened_by' => 'WP-07 R7',
    ],
    // plan-WP-07: the trust token (decision 21), the last second step (22), step-up (25), sign-out keeping trust (R4).
    'device_sessions' => [
        'trust_token_hash' => 'WP-07 21', 'second_step_at' => 'WP-07 22', 'step_up_at' => 'WP-07 25', 'ended_at' => 'WP-07 R4',
    ],
    // plan-WP-07 departure B-A2: a code is checked only on a surface of the audience it was sent for.
    'otp_codes' => ['audience' => 'WP-07 B-A2'],
    // plan-WP-09: no health data for a content editor, enforced by the database (decision 30); the system role a custom
    // role goes back to, for its permission ceiling (decision 55).
    'roles' => ['code' => 'D3', 'account_kind' => 'D3', 'no_health_data' => 'WP-09 30', 'based_on_role_id' => 'WP-09 55'],
    // plan-WP-09: publish at a time (decision 41) and the order on the website (decision 42a, handed over by plan-WP-10).
    'cms_entries' => ['scheduled_version_id' => 'WP-09 41', 'scheduled_for' => 'WP-09 41', 'sort' => 'WP-09 42a'],
    // plan-WP-10 decision 24 (CR-19): which health videos anybody may see without signing in.
    // plan-WP-23: why a film failed, speech and subtitles, the doctor's yes to the website, and when the files went (023000).
    'health_videos' => [
        'is_public' => 'CR-19',
        'fail_code' => 'WP-23 7', 'has_speech' => 'WP-23 24', 'caption_file_id' => 'WP-23 24', 'public_allowed' => 'WP-23 24',
        'source_removed_at' => 'WP-23 11', 'files_removed_at' => 'WP-23 26', 'person_shown_at' => 'WP-23 31', 'person_shown_reason' => 'WP-23 31',
        'film_cover_file_id' => 'WP-23b 023120',
    ],
    // plan-WP-11: the application (decisions 7, 8, 11), the registration's end date and the floor under bookability (17, 23,
    // 24), a profile change that waits (47), the two account-recovery marks (50), the tombstone (58).
    'doctors' => [
        'submitted_at' => 'WP-11 7', 'bmdc_number_key' => 'WP-11 8', 'reapply_allowed_from' => 'WP-11 11', 'erase_after' => 'WP-11 11',
        'retention_override_by' => 'WP-11 11', 'retention_override_reason' => 'WP-11 11', 'credentials_valid_until' => 'WP-11 17',
        'is_hidden' => 'WP-11 23', 'pending_bio_en' => 'WP-11 47', 'pending_bio_bn' => 'WP-11 47', 'pending_photo_file_id' => 'WP-11 47',
        'pending_submitted_at' => 'WP-11 47', 'phone_changed_at' => 'WP-11 50', 'phone_changed_by' => 'WP-11 50',
        'second_step_reset_at' => 'WP-11 50', 'second_step_reset_by' => 'WP-11 50', 'erased_at' => 'WP-11 58',
    ],
    'doctor_credentials' => ['warned_at' => 'WP-11 15'],
    // plan-WP-12: the end of the hold (decision 16), the price row, our share and the rules as they were shown (18, 28, 29), the
    // doctor who cannot come (31), what is owed back and where to (22, 29).
    'bookings' => [
        'pay_by' => 'WP-12 16', 'fee_schedule_id' => 'WP-12 18', 'platform_fee_bp' => 'WP-12 18', 'rules' => 'WP-12 29',
        'doctor_out_since' => 'WP-12 31', 'doctor_out_called_at' => 'WP-12 31', 'doctor_out_called_by' => 'WP-12 31',
        'refund_bp' => 'WP-12 29', 'refund_reason' => 'WP-12 29', 'refund_decided_at' => 'WP-12 29', 'refund_settled_at' => 'WP-12 29',
        'refund_to' => 'WP-12 29',
    ],
    // plan-WP-12, 012030 and 012040: the end of a consult, the supervisor behind an offer, when somebody was told about a patient; and
    // who overruled a no-show, when and why.
    'queue_entries' => ['ended_at' => 'WP-12 38', 'offered_by' => 'WP-12 40', 'attention_at' => 'WP-12 38'],
    'no_show_records' => ['overridden_at' => 'WP-12 42', 'overridden_by' => 'WP-12 42', 'override_reason' => 'WP-12 42'],
    // plan-WP-19: who acted, the key of the tap, the time before and after; "fits me" on a time the doctor chose.
    'booking_interventions' => ['acted_by_user_id' => 'WP-19 14', 'once_key' => 'WP-19 12', 'old_start' => 'WP-19 12', 'new_start' => 'WP-19 12'],
    'referrals' => ['expires_at' => 'WP-12 43', 'decided_at' => 'WP-12 43'],
    'schedule_exceptions' => ['created_by' => 'WP-11 32', 'slot_minutes' => 'WP-11 32', 'modes' => 'WP-11 32', 'speciality_id' => 'WP-11 32'],
    'slots' => ['release_to' => 'WP-11 34', 'speciality_id' => 'WP-11 34'],
    'duty_shifts' => [
        'published_at' => 'WP-11 40', 'published_by' => 'WP-11 40', 'cancelled_at' => 'WP-11 40', 'cancelled_by' => 'WP-11 40',
        'cancel_reason' => 'WP-11 40', 'hourly_rate_taka' => 'WP-11 40',
    ],
    // plan-WP-04 review item R7: the cause a rule-made refund is for, so the same cause is never refunded twice.
    // plan-WP-13: the number the bank knows, the try before, the entry of the debt, the booking, where the money came from, the
    // base, what is still to send, the second person, and when to ask the bank again (013010).
    'refunds' => [
        'cause_ref' => 'WP-04 R7', 'gateway_refund_no' => 'WP-13 24', 'retry_of_id' => 'WP-13 25', 'debt_entry_id' => 'WP-13 17',
        'booking_id' => 'WP-13 22', 'from_payment_taka' => 'WP-13 G1', 'base_taka' => 'WP-13 20', 'to_send_taka' => 'WP-13 17',
        'second_person_needed' => 'WP-13 44', 'next_check_at' => 'WP-13 24', 'checks' => 'WP-13 24',
    ],
    // plan-WP-13: why a payment is held and what the bank confirmed, how to ask again, why its money was not used (013005).
    'payments' => [
        'hold_reason' => 'WP-13 15', 'confirmed_paisa' => 'WP-13 15', 'session_key' => 'WP-13 6', 'page_address_enc' => 'WP-13 6',
        'unused_reason' => 'WP-13 13', 'unused_entry_id' => 'WP-13 13', 'next_check_at' => 'WP-13 12', 'checks' => 'WP-13 12', 'compared_at' => 'WP-13 42',
    ],
    // WP-13a: which due a line asks for, so that a late payment finds the very dues it was for (013010).
    'checkout_lines' => ['patient_due_id' => 'WP-13 13'],
    // plan-WP-13: the basket that holds a due, the part a refund has eaten, the rest (013010).
    'patient_dues' => ['in_checkout_id' => 'WP-13 31', 'netted_taka' => 'WP-13 27', 'owed_taka' => 'WP-13 27'],
    // plan-WP-13: the account the money goes to, copied when the batch is made, and that the bank sent it back (013020).
    // And who said that an item was paid or failed (013025).
    'payout_items' => ['account_enc' => 'WP-13 40', 'account_last4' => 'WP-13 40', 'returned_at' => 'WP-13 40', 'return_entry_id' => 'WP-13 40',
        'marked_by' => 'WP-13 40', 'marked_at' => 'WP-13 40'],
    // plan-WP-13: the file of the bank counts once, in paisa, with one entry; a row may be a refund or wallet money to a card (013025).
    'settlement_imports' => ['column_map' => 'WP-13 43', 'file_sha256' => 'WP-13 43', 'net_paisa' => 'WP-13 43', 'journal_entry_id' => 'WP-13 43'],
    'settlement_rows' => ['kind' => 'WP-13 43', 'amount_paisa' => 'WP-13 43', 'fee_paisa' => 'WP-13 43', 'refund_id' => 'WP-13 43', 'wallet_payout_id' => 'WP-13 43', 'repeat_no' => 'WP-13 43'],
    // plan-WP-05 departure 35 (R1): the expiring UPDATE stamps what the lot held, for the expiry debit check.
    // plan-WP-14: the shop tier of a basket, how a use ended, and who switched a coupon on, and when (014000, 014010).
    'checkouts' => ['perk_tier_id' => 'WP-14 1'],
    'coupon_redemptions' => ['reversed_as' => 'WP-14 5'],
    'coupons' => ['switched_on_by' => 'WP-14 8', 'switched_on_at' => 'WP-14 8'],
    // plan-WP-14, migration 014020: in which month a friend was asked for, that nobody is paid for them, and the basket that counted.
    'invite_redemptions' => ['asked_month' => 'WP-14 7', 'passed_over_at' => 'WP-14 7', 'qualified_checkout_id' => 'WP-14 7'],
    'token_lots' => ['expired_tokens' => 'WP-05 35', 'expired_at' => 'WP-05 35'],
    // plan-WP-15, migrations 015000 and 015010: the row is the order, the state and the proof of a message (decisions 1, 2, 4, 6,
    // 7, 9); to_enc is a number that is no login, while the row is open; whom a planned reminder is about.
    'message_logs' => [
        'pot' => 'WP-15 6', 'circle' => 'WP-15 9', 'user_id' => 'WP-15 9', 'person_id' => 'WP-15 9', 'about_type' => 'WP-15 13', 'about_id' => 'WP-15 13',
        'once_key' => 'WP-15 3', 'notification_id' => 'WP-15 1', 'notification_at' => 'WP-15 1', 'template_version' => 'WP-15 1', 'to_enc' => 'WP-15 1',
        'parts' => 'WP-15 5', 'attempts' => 'WP-15 2', 'again_after_unknown' => 'WP-15 2', 'due_at' => 'WP-15 2', 'valid_until' => 'WP-15 7',
        'claimed_at' => 'WP-15 2', 'sent_at' => 'WP-15 1', 'delivered_at' => 'WP-15 4', 'must_arrive' => 'WP-15 7', 'followed_up_at' => 'WP-15 7',
        'reason' => 'WP-15 7',
    ],
    'scheduled_notifications' => ['person_id' => 'WP-15 15'],
    // plan-WP-15, migrations 015020 and 015025: the danger word and who has seen it (22), who wrote last (21), whom a task names, where it
    // comes from and how often we tried (23), whom a complaint is about, its steps and its times (26 to 30).
    'support_threads' => [
        'urgent_at' => 'WP-15 22', 'urgent_seen_at' => 'WP-15 22', 'urgent_seen_by' => 'WP-15 22',
        'last_message_at' => 'WP-15 21', 'last_side' => 'WP-15 21', 'first_reply_at' => 'WP-15 21',
    ],
    'support_tasks' => [
        'user_id' => 'WP-15 23', 'source_type' => 'WP-15 23', 'source_id' => 'WP-15 23', 'tries' => 'WP-15 23', 'done_at' => 'WP-15 23',
        'done_by' => 'WP-15 23', 'late_told_at' => 'WP-15 23',
    ],
    'complaints' => [
        'about_doctor_id' => 'WP-15 26', 'about_user_id' => 'WP-15 30', 'contact_message_id' => 'WP-15 32', 'clinical' => 'WP-15 30',
        'urgent_at' => 'WP-15 22', 'urgent_seen_at' => 'WP-15 22', 'urgent_seen_by' => 'WP-15 22', 'first_reply_at' => 'WP-15 31',
        'resolved_at' => 'WP-15 27', 'reopened_count' => 'WP-15 27', 'soon_told_at' => 'WP-15 27', 'late_told_at' => 'WP-15 27',
    ],
    'complaint_events' => ['changed' => 'WP-15 27', 'seq' => 'WP-15 27'],
    // plan-WP-15, migration 015030: whose review it is, what was written, why only the stars count, when it was taken down and counted.
    'reviews' => ['doctor_id' => 'WP-15 35', 'comment_enc' => 'WP-15 36', 'words_left_out' => 'WP-15 36', 'taken_down_at' => 'WP-15 36', 'counted_at' => 'WP-15 38'],
    // plan-WP-16, migration 016000: the gate, the looks, the one open question of a call; who is connected, could not come in or was
    // taken out; the tries on a code and its terms; the doctor who heard a spoken yes.
    'call_sessions' => [
        'node' => 'WP-16 10', 'opened_by_role' => 'WP-16 2', 'gate_opened_at' => 'WP-16 8', 'gate_reason' => 'WP-16 8', 'last_seen_at' => 'WP-16 9',
        'closed_at' => 'WP-16 18', 'together_seconds' => 'WP-16 17', 'decide_until' => 'WP-16 17', 'decided_at' => 'WP-16 17', 'decision' => 'WP-16 17',
        'decided_by' => 'WP-16 17', 'decided_by_system' => 'WP-16 17', 'doctor_statement' => 'WP-16 17', 'doctor_statement_note' => 'WP-16 17',
        'doctor_statement_at' => 'WP-16 17',
        // 016010: the wait for the recorder and the clock of a consent by voice.
        'recorder_asked_at' => 'WP-16 26', 'recorder_waived_at' => 'WP-16 26', 'consent_until' => 'WP-16 24', 'consent_agreed_at' => 'WP-16 24',
        'consent_confirmed_at' => 'WP-16 24',
    ],
    // plan-WP-16, migrations 016010 and 016020: a recording in sealed pieces, one copy for everybody who may watch, a review without points.
    'recordings' => ['gap_ms' => 'WP-16 26', 'keep_from_ms' => 'WP-16 24', 'not_recorded_reason' => 'WP-16 26', 'transcript_opened_at' => 'WP-16 28'],
    'recording_tracks' => [
        'piece_no' => 'WP-16 23', 'track_sid' => 'WP-16 22', 'started_at' => 'WP-16 23', 'ended_at' => 'WP-16 23', 'next_piece_at' => 'WP-16 23',
        'offset_ms' => 'WP-16 23', 'sha256' => 'WP-16 27', 'sealed_at' => 'WP-16 27', 'clear_deleted_at' => 'WP-16 27', 'intake_key' => 'WP-16 27',
        'failed_reason' => 'WP-16 23', 'refused_files' => 'WP-16 27',
    ],
    'recording_replays' => ['kind' => 'WP-16 31', 'tries' => 'WP-16 31', 'ready_at' => 'WP-16 31'],
    'recording_requests' => ['reason_enc' => 'WP-16 36', 'delivered_by' => 'WP-16 36'],
    'quality_reviews' => ['criteria' => 'WP-16 38', 'assigned_at' => 'WP-16 38'],
    'call_participants' => [
        'connected' => 'WP-16 9', 'token_at' => 'WP-16 11', 'tried_at' => 'WP-16 11', 'tried_reason' => 'WP-16 11', 'seen_at' => 'WP-16 9',
        'removed_at' => 'WP-16 5', 'removed_reason' => 'WP-16 5', 'video_seconds' => 'WP-16 15', 'device_session_id' => 'WP-16 5',
    ],
    'call_invites' => ['wrong_tries' => 'WP-16 7', 'terms_version' => 'WP-16 7', 'phone_hash' => 'WP-16 6', 'phone_last3' => 'WP-16 6'],
    'consent_records' => ['heard_by_doctor_id' => 'WP-16 8'],
    // plan-WP-17, migrations 017000 and 017010: contents (decisions 4, 10, 13, 15 to 17), how a medicine is taken (5), the signed
    // words with their seal (20, 23), who cancelled (26), who closed a consult and why (24). The chat says since
    // when another doctor has the patient (WP-16, decision of 30 Dec 2026).
    'medicines' => ['contents_closed_at' => 'WP-17 15'],
    'medicine_interactions' => [
        'entered_by' => 'WP-17 17', 'confirmed_by' => 'WP-17 17', 'ended_by' => 'WP-17 17', 'end_confirmed_by' => 'WP-17 17',
    ],
    'prescription_items' => [
        'schedule_kind' => 'WP-17 5', 'dose_unit' => 'WP-17 5', 'dose_amount' => 'WP-17 5', 'every_hours' => 'WP-17 5', 'step_days' => 'WP-17 5',
        'week_days' => 'WP-17 5', 'month_day' => 'WP-17 5', 'max_per_day' => 'WP-17 5', 'times_total' => 'WP-17 5', 'until_next_visit' => 'WP-17 6',
        'continues_item_id' => 'WP-17 5', 'own_words_agree' => 'WP-17 5',
    ],
    'prescription_warnings' => ['code' => 'WP-17 9', 'detail_enc' => 'WP-17 20', 'override_reason_enc' => 'WP-17 20'],
    'prescription_versions' => [
        'safety_facts_enc' => 'WP-17 7', 'patient_words_enc' => 'WP-17 20', 'record_words_enc' => 'WP-17 20', 'record_hash' => 'WP-17 20',
        'check_number_enc' => 'WP-17 35', 'seal' => 'WP-17 23', 'seal_key_id' => 'WP-17 23', 'cancelled_at' => 'WP-17 26', 'cancelled_by' => 'WP-17 26',
    ],
    'medication_reminders' => ['step_days' => 'WP-17 37', 'week_days' => 'WP-17 37', 'month_day' => 'WP-17 37', 'minutes_before' => 'WP-17 37'],
    'consults' => ['close_reason_enc' => 'WP-17 24', 'closed_by' => 'WP-17 24', 'closed_for_doctor' => 'WP-17 24', 'doctor_changed_at' => 'WP-16 19'],
    'consult_notes' => ['closed_unsigned_at' => 'WP-19 9'],
    'doctor_chats' => ['claimed_shift_id' => 'WP-19 24', 'release_reason' => 'WP-19 24', 'pay_by' => 'WP-21 17'],
    // What a copy is called in its store, until when its data go, and what a restore proved.
    'backup_runs' => ['label' => 'WP-25 1', 'data_until' => 'WP-25 1', 'proof' => 'WP-25 5'],
];

/** Spec columns with another name: health data is encrypted, and an encrypted column says so (plan-WP-17 decision 20). */
const SPEC_COLUMN_RENAMES = [
    'prescription_warnings.detail' => 'detail_enc',
    'prescription_warnings.override_reason' => 'override_reason_enc',
    'recording_requests.reason' => 'reason_enc',
];

/** Spec columns that are not built, each with the decision (CR-16-04: who watched and why stands in the access log; no HLS). */
const SPEC_COLUMNS_NOT_BUILT = ['recording_replays.purpose' => 'CR-16-04', 'recording_replays.hls_prefix' => 'CR-16-04',
    // The table refuses every UPDATE, so nothing could fill it: deletion_shipments says what was sent.
    'deletion_logs.shipped_at' => 'WP-25 13'];

/**
 * Spec columns built with another type or NULL rule, each with the plan decision (plan-WP-04 unless marked).
 *
 * @var array<string, array{type: string, nullable: bool, why: string}>
 */
const SPEC_COLUMN_CHANGES = [
    // A SHA-256 of the invite code is 32 raw bytes; every *_hash column is bytea (decision 12).
    'call_invites.code_hash' => ['type' => 'bytea', 'nullable' => false, 'why' => 'D12'],
    'call_invites.invited_user_id' => ['type' => 'uuid', 'nullable' => true, 'why' => 'WP-16 6: the number may have no account'],
    // An instant booking has no doctor until one is assigned, and its consult is made with the booking (decision 5).
    'consults.doctor_id' => ['type' => 'uuid', 'nullable' => true, 'why' => 'D5'],
    // A piece is written down before the recorder is asked; a review is handed out before it has points (plan-WP-16 decisions 22 and 38).
    'recording_tracks.egress_id' => ['type' => 'text', 'nullable' => true, 'why' => 'WP-16 22'],
    'quality_reviews.scores' => ['type' => 'jsonb', 'nullable' => true, 'why' => 'WP-16 38'],
    // A deletion takes the words and leaves the row (decision 36).
    'recording_requests.reason' => ['type' => 'text', 'nullable' => true, 'why' => 'WP-16 36'],
    // Nobody of the medical leads may judge it: it waits (decision 38).
    'quality_reviews.reviewer_id' => ['type' => 'uuid', 'nullable' => true, 'why' => 'WP-16 38'],
    'quality_reviews.total_score' => ['type' => 'int2', 'nullable' => true, 'why' => 'WP-16 38'],
    // The row of a health video exists before its film has arrived (plan-WP-23 decision 3).
    'health_videos.source_file_id' => ['type' => 'uuid', 'nullable' => true, 'why' => 'WP-23 D3'],
    // Somebody who is locked out, and a doctor, have no person (plan-WP-15 decision 23).
    'support_tasks.person_id' => ['type' => 'uuid', 'nullable' => true, 'why' => 'WP-15 23'],
    // A row waits before its number is read and before a service takes it; a code and an erased text are empty (plan-WP-15).
    'message_logs.to_hash' => ['type' => 'bytea', 'nullable' => true, 'why' => 'WP-15 1'],
    'message_logs.to_masked' => ['type' => 'text', 'nullable' => true, 'why' => 'WP-15 1'],
    'message_logs.body_enc' => ['type' => 'text', 'nullable' => true, 'why' => 'WP-15 18'],
    'message_logs.provider' => ['type' => 'text', 'nullable' => true, 'why' => 'WP-15 4'],
];

/** @return array<string, array{append_only: bool, has_id: bool, columns: array<string, array{type: string, nullable: bool}>}> */
function specTables(): array
{
    /** @var array<string, array{append_only: bool, has_id: bool, columns: array<string, array{type: string, nullable: bool}>}> */
    return json_decode((string) file_get_contents(base_path('tests/Schema/spec02-columns.json')), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, array{type: string, nullable: bool}> */
function liveColumns(string $table): array
{
    $rows = DB::select(
        "SELECT column_name, udt_name, is_nullable FROM information_schema.columns
         WHERE table_schema = 'public' AND table_name = ? ORDER BY ordinal_position",
        [$table],
    );

    $columns = [];
    foreach ($rows as $row) {
        $columns[$row->column_name] = ['type' => $row->udt_name, 'nullable' => $row->is_nullable === 'YES'];
    }

    return $columns;
}

it('reads the spec file: 164 tables of M01 to M16 (105 of WP-03 and WP-04, 56 of WP-05, 1 of WP-20, 2 of WP-21)', function (): void {
    expect(count(specTables()))->toBe(164);
});

it('has every spec table and column with the spec type and NULL rule', function (): void {
    $problems = [];

    foreach (specTables() as $table => $spec) {
        $live = liveColumns($table);
        if ($live === []) {
            $problems[] = "{$table}: table missing";

            continue;
        }

        foreach ($spec['columns'] as $column => $want) {
            if (isset(SPEC_COLUMNS_NOT_BUILT["{$table}.{$column}"])) {
                continue;
            }
            $want = SPEC_COLUMN_CHANGES["{$table}.{$column}"] ?? $want;
            $have = $live[SPEC_COLUMN_RENAMES["{$table}.{$column}"] ?? $column] ?? null;
            if ($have === null) {
                $problems[] = "{$table}.{$column}: missing";
            } elseif ($have['type'] !== $want['type']) {
                $problems[] = "{$table}.{$column}: type {$have['type']}, spec {$want['type']}";
            } elseif ($have['nullable'] !== $want['nullable']) {
                $problems[] = "{$table}.{$column}: ".($have['nullable'] ? 'NULL' : 'NOT NULL').', spec '.($want['nullable'] ? 'NULL' : 'NOT NULL');
            }
        }
    }

    expect($problems)->toBe([]);
});

it('has no column the spec does not list, except the common columns and named departures', function (): void {
    $problems = [];

    foreach (specTables() as $table => $spec) {
        $common = $spec['has_id'] ? ['id', 'created_at'] : ['created_at'];
        if (! $spec['append_only']) {
            $common[] = 'updated_at';
        }

        $allowed = array_merge(array_keys($spec['columns']), $common, array_keys(SPEC_COLUMN_DEPARTURES[$table] ?? []));
        foreach (array_keys(liveColumns($table)) as $column) {
            if (! in_array($column, $allowed, true)) {
                $problems[] = "{$table}.{$column}";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('gives every table its common columns: uuid id (unless the key is composite), created_at, updated_at unless append-only', function (): void {
    $problems = [];

    foreach (specTables() as $table => $spec) {
        $live = liveColumns($table);
        if ($live === []) {
            $problems[] = "{$table}: table missing";

            continue;
        }

        if ($spec['has_id'] && ($live['id']['type'] ?? null) !== 'uuid') {
            $problems[] = "{$table}.id: not uuid";
        }
        if (! $spec['has_id'] && isset($live['id'])) {
            $problems[] = "{$table}.id: the spec says composite key, no id";
        }
        if (($live['created_at']['type'] ?? null) !== 'timestamptz' || $live['created_at']['nullable']) {
            $problems[] = "{$table}.created_at: must be timestamptz NOT NULL";
        }
        if ($spec['append_only'] && isset($live['updated_at'])) {
            $problems[] = "{$table}.updated_at: append-only tables have none";
        }
        if (! $spec['append_only'] && (($live['updated_at']['type'] ?? null) !== 'timestamptz' || $live['updated_at']['nullable'])) {
            $problems[] = "{$table}.updated_at: must be timestamptz NOT NULL";
        }
    }

    expect($problems)->toBe([]);
});
