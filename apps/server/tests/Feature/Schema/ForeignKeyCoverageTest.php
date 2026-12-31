<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * plan-WP-05 review item R14: every reference column (a uuid or uuid[] whose name ends in _id, _ids, _by or _to) has a
 * foreign key, unless it is named here with its reason. The same columns are listed under "No FK by design" in
 * app/Core/README.md and the module READMEs; a new column with no FK must join both lists in the same change.
 */
const FK_COVERAGE_EXCEPTIONS = [
    // Very large or partitioned logs; users and persons are tombstoned, never deleted (WP-02, WP-03).
    'access_logs.user_id' => 'partitioned log',
    'access_logs.subject_id' => 'polymorphic',
    'audit_logs.actor_user_id' => 'partitioned log',
    'audit_logs.acting_for_person_id' => 'partitioned log',
    'audit_logs.subject_id' => 'polymorphic',
    'audit_logs.device_session_id' => 'partitioned log; device sessions are pruned',
    'auth_events.device_session_id' => 'append-only (a SET NULL is an UPDATE); device sessions are pruned (plan-WP-07)',
    'audit_logs.request_id' => 'a request id, no table',
    'notifications.user_id' => 'partitioned',
    'notifications.person_id' => 'partitioned',
    'call_quality_stats.call_participant_id' => 'partitioned',
    'call_quality_stats.consult_id' => 'partitioned',
    'scheduled_notifications.notification_id' => 'notifications is partitioned',
    'message_logs.notification_id' => 'notifications is partitioned (plan-WP-15)',
    'message_logs.user_id' => 'partitioned; a message outlives its login for its 30 days (plan-WP-15)',
    'message_logs.person_id' => 'partitioned; the same',
    'message_logs.about_id' => 'polymorphic (plan-WP-15 decision 13)',
    'booking_interventions.notification_id' => 'notifications is partitioned',
    'health_video_events.user_id' => 'partitioned, append-only (decision 4)',
    'health_video_events.video_id' => 'partitioned, append-only (decision 4)',
    // Records that outlive what they describe.
    'deletion_logs.person_id' => 'outlives what it describes',
    'deletion_logs.record_id' => 'outlives what it describes',
    'deletion_logs.job_run_id' => 'a job run id, no table',
    'recording_access_logs.user_id' => 'audit log that outlives the recording',
    'recording_access_logs.recording_id' => 'audit log that outlives the recording',
    // Polymorphic: the Action checks the target.
    'access_grants.grantee_id' => 'polymorphic',
    'access_grants.item_id' => 'polymorphic',
    'checkouts.purpose_id' => 'polymorphic',
    'checkout_lines.payee_id' => 'polymorphic',
    'consent_records.target_id' => 'polymorphic',
    'emergency_accesses.context_id' => 'polymorphic',
    'fraud_signals.subject_id' => 'polymorphic',
    'privacy_rules.item_id' => 'polymorphic',
    'recording_access_logs.basis_id' => 'polymorphic',
    'scheduled_notifications.ref_id' => 'polymorphic',
    'timeline_entries.ref_id' => 'polymorphic',
    'support_tasks.source_id' => 'polymorphic (plan-WP-15 decision 23)',
    'user_roles.scope_id' => 'polymorphic',
    'settings.scope_id' => 'polymorphic setting scope',
    'setting_changes.scope_id' => 'polymorphic setting scope',
    'money_approvals.subject_id' => 'polymorphic (plan-WP-13 decision 44)',
    'night_runs.last_id' => 'the kept place in payments, refunds or wallet_payouts (plan-WP-13 decision 42)',
    'night_runs.stopped_at_id' => 'the row it stopped at, a payment or a refund (plan-WP-13 decision 42)',
    'journal_entries.source_id' => 'polymorphic ledger source',
    'ledger_accounts.owner_id' => 'polymorphic ledger owner',
    'ai_jobs.subject_id' => 'polymorphic (decision 4)',
    'ai_draft_diffs.final_id' => 'polymorphic (decision 4)',
    'ai_chat_messages.source_id' => 'polymorphic: the approved text or the kind of doctor (plan-WP-21, 021000)',
    'ai_draft_items.source_id' => 'polymorphic: form, voice note or record (plan-WP-20, 020000)',
    'entitlement_usages.source_id' => 'polymorphic, checked by its guard (decision 10)',
    'personal_access_tokens.tokenable_id' => 'framework, polymorphic',
    // Kit cache, framework tables, and device sessions (pruned by retention while the records stay).
    'ledger_balances.last_entry_id' => 'cache of the journal',
    'consent_records.device_session_id' => 'device sessions are pruned, consents kept',
    'doctor_consent_records.device_session_id' => 'device sessions are pruned, consents kept (plan-WP-11 decision 9)',
    'prescription_versions.signed_device_session_id' => 'device sessions are pruned, prescriptions kept',
    'sessions.user_id' => 'framework session table',
    // Arrays cannot carry a FK.
    'ai_draft_items.source_segment_ids' => 'array',
    'ai_live_prompts.source_segment_ids' => 'array',
    'danger_sign_checks.ticked_sign_ids' => 'array',
    'queue_entries.declined_doctor_ids' => 'array',
    'insurance_claims.document_file_ids' => 'array (decision 4)',
    'data_rights_requests.last_notice_to' => 'array (plan-WP-08 decision 51)',
    // spec/02 names no FK (plan-WP-03).
    'bookings.cancelled_by' => 'spec/02 names none',
    'booking_status_history.changed_by' => 'spec/02 names none',
];

it('has a foreign key on every reference column, except the named ones (R14)', function (): void {
    $missing = array_map(fn (object $row): string => $row->col, DB::select(
        "SELECT c.relname || '.' || a.attname AS col
         FROM pg_class c
         JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema()
         JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
         WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition
           AND a.atttypid IN ('uuid'::regtype, 'uuid[]'::regtype)
           AND a.attname ~ '(_id|_ids|_by|_to)$'
           AND NOT EXISTS (SELECT 1 FROM pg_constraint k WHERE k.contype = 'f' AND k.conrelid = c.oid AND a.attnum = ANY (k.conkey))
         ORDER BY 1"
    ));
    $named = array_keys(FK_COVERAGE_EXCEPTIONS);
    sort($named);

    expect(array_values(array_diff($missing, $named)))->toBe([], 'reference columns with no FK and no reason')
        ->and(array_values(array_diff($named, $missing)))->toBe([], 'named exceptions that now have a FK or no longer exist');
});
