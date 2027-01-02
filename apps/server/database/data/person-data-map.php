<?php

declare(strict_types=1);

/*
 * The person-data map (plan-WP-08 decision 31): what an export and an erasure do with EVERY column that holds or points
 * at a person. Read by App\Core\DataRights\PersonDataMap; tests/Feature/Core/DataRights/PersonDataMapTest.php fails the
 * build when a foreign key to `persons` or `users`, a column of the Core README "No FK by design" list or a column of
 * `identifying_columns` has no row here.
 *
 * rows: 'table.column' => the five fields, and `later` on a row that is not built.
 *   subject      'person' (the default kind: a patient or a dependant) or 'user' (a login with no person: doctor,
 *                staff, partner; handled by a UserDataSection of its own work package, decision 31).
 *   export       the key of the section that exports it, or 'none: <reason>'.
 *   erase        'delete', 'anonymise:<column,column>', 'keep_tombstoned: <legal reason>' or
 *                'keep_until_retention:<setting key>' (App\Core\DataRights\ErasureStrategy reads it).
 *   owner_wp     the work package that builds the section.
 *   implemented  true only when a registered section handles it; each later work package flips its own rows, and
 *                WP-26's trace check requires none left false, unless the row has the sixth field:
 *   later        'nothing writes here: <why>', only on a row that is not implemented. It counts only together with
 *                tests/Architecture/OpenPersonRowsTest.php, which fails as soon as code writes into that table. Then
 *                the section is built, the field goes and `implemented` becomes true.
 *
 * actor_reference: columns that only record who did something. Kept; the `users` row they point at becomes a
 * tombstone. They need no row, but a new one is still seen by the test (it must join this list or get a row).
 *
 * identifying_columns: columns that identify a person without any id (decision 31 point 4). Each has a row too.
 */

return [
    'rows' => [
        // M02 Accounts (WP-08).
        'persons.id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'keep_tombstoned: the row stays as the tombstone other records point at ("Erased person", fields emptied, erased_at)', 'owner_wp' => 'WP-08', 'implemented' => true],
        'persons.user_id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'keep_tombstoned: points at the login, which is tombstoned by TombstoneLogin', 'owner_wp' => 'WP-08', 'implemented' => true],
        'person_identities.person_id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'person_allergies.person_id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'keep_tombstoned: doctor-recorded entries are clinical records kept restricted (BR-13); patient-recorded entries are deleted', 'owner_wp' => 'WP-08', 'implemented' => true],
        'person_conditions.person_id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'keep_tombstoned: doctor-recorded entries are clinical records kept restricted (BR-13); patient-recorded entries are deleted', 'owner_wp' => 'WP-08', 'implemented' => true],
        'privacy_rules.person_id' => ['subject' => 'person', 'export' => 'accounts.profile', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'privacy_rules.hidden_from_user_id' => ['subject' => 'person', 'export' => 'none: the rule is another person\'s choice', 'erase' => 'keep_tombstoned: the rule belongs to the other person and points at the tombstoned login', 'owner_wp' => 'WP-08', 'implemented' => true],
        'family_groups.holder_user_id' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'keep_tombstoned: a group that lives on is handed to another adult first; a group that dissolves keeps no holder', 'owner_wp' => 'WP-08', 'implemented' => true],
        'family_groups.name' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'anonymise:name', 'owner_wp' => 'WP-08', 'implemented' => true],
        'family_members.person_id' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'keep_tombstoned: the person leaves every group; the left row is the record of who managed whom', 'owner_wp' => 'WP-08', 'implemented' => true],
        'account_invitations.person_id' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'account_invitations.accepted_user_id' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'account_invitations.phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'account_invitations.phone_last3' => ['subject' => 'person', 'export' => 'accounts.family', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'caregiver_links.person_id' => ['subject' => 'person', 'export' => 'accounts.caregivers', 'erase' => 'keep_tombstoned: every link is ended; the ended row is the record of who acted for the person', 'owner_wp' => 'WP-08', 'implemented' => true],
        'caregiver_links.caregiver_user_id' => ['subject' => 'person', 'export' => 'accounts.caregivers', 'erase' => 'keep_tombstoned: every link is ended; the ended row is the record of who acted for the person', 'owner_wp' => 'WP-08', 'implemented' => true],
        'access_grants.person_id' => ['subject' => 'person', 'export' => 'accounts.caregivers', 'erase' => 'keep_tombstoned: every grant is revoked; the revoked row is the record of who could see what', 'owner_wp' => 'WP-08', 'implemented' => true],
        'access_grants.grantee_id' => ['subject' => 'person', 'export' => 'accounts.caregivers', 'erase' => 'keep_tombstoned: every grant is revoked; the revoked row is the record of who could see what', 'owner_wp' => 'WP-08', 'implemented' => true],
        'consent_records.person_id' => ['subject' => 'person', 'export' => 'accounts.consent', 'erase' => 'keep_until_retention:retention.consent_records.years_after_close', 'owner_wp' => 'WP-08', 'implemented' => true],
        'data_rights_requests.person_id' => ['subject' => 'person', 'export' => 'accounts.requests', 'erase' => 'keep_until_retention:retention.data_rights.years', 'owner_wp' => 'WP-08', 'implemented' => true],
        'data_rights_requests.details_enc' => ['subject' => 'person', 'export' => 'accounts.requests', 'erase' => 'anonymise:details_enc', 'owner_wp' => 'WP-08', 'implemented' => true],
        'data_rights_requests.outcome_enc' => ['subject' => 'person', 'export' => 'accounts.requests', 'erase' => 'anonymise:outcome_enc', 'owner_wp' => 'WP-08', 'implemented' => true],
        'export_jobs.person_id' => ['subject' => 'person', 'export' => 'none: the export itself; its file is deleted at erasure', 'erase' => 'keep_until_retention:retention.exports.days', 'owner_wp' => 'WP-08', 'implemented' => true],
        'legal_holds.person_id' => ['subject' => 'person', 'export' => 'none: a legal hold is not shown to the person (decision 34)', 'erase' => 'keep_tombstoned: a live hold blocks erasure; a released hold is kept as the legal record', 'owner_wp' => 'WP-08', 'implemented' => true],

        // M01 Foundation and the Core logs the erasure keeps or deletes (WP-08, decision 33).
        'users.id' => ['subject' => 'person', 'export' => 'foundation.security', 'erase' => 'keep_tombstoned: the login is tombstoned by TombstoneLogin (status erased); other records point at it', 'owner_wp' => 'WP-08', 'implemented' => true],
        'users.phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'anonymise:phone_hash', 'owner_wp' => 'WP-08', 'implemented' => true],
        'user_roles.user_id' => ['subject' => 'person', 'export' => 'foundation.security', 'erase' => 'keep_tombstoned: every role is revoked; the row is the record of who held which role', 'owner_wp' => 'WP-08', 'implemented' => true],
        'user_two_factor.user_id' => ['subject' => 'person', 'export' => 'none: two-step secrets are never exported', 'erase' => 'keep_tombstoned: two-step is forced on and its secrets cleared by TombstoneLogin', 'owner_wp' => 'WP-08', 'implemented' => true],
        'device_sessions.user_id' => ['subject' => 'person', 'export' => 'foundation.security', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'auth_events.user_id' => ['subject' => 'person', 'export' => 'none: security log of the login', 'erase' => 'keep_until_retention:retention.auth_events.days', 'owner_wp' => 'WP-08', 'implemented' => true],
        'auth_events.phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'keep_until_retention:retention.auth_events.days', 'owner_wp' => 'WP-08', 'implemented' => true],
        'auth_tickets.user_id' => ['subject' => 'person', 'export' => 'none: short-lived sign-in tickets', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'otp_codes.phone_hash' => ['subject' => 'person', 'export' => 'none: short-lived sign-in codes', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'phone_change_requests.user_id' => ['subject' => 'person', 'export' => 'foundation.security', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'phone_change_requests.old_phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'phone_change_requests.new_phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'phone_change_requests.new_phone_enc' => ['subject' => 'person', 'export' => 'foundation.security', 'erase' => 'anonymise:new_phone_enc', 'owner_wp' => 'WP-08', 'implemented' => true],
        // No key to a person: the ID photo of a number move hangs on its request.
        'phone_change_evidence.request_id' => ['subject' => 'person', 'export' => 'none: the photo staff compared, deleted after its days', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'idempotency_keys.user_id' => ['subject' => 'person', 'export' => 'none: technical replay keys', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'sessions.user_id' => ['subject' => 'person', 'export' => 'none: framework web session', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'sessions.payload' => ['subject' => 'person', 'export' => 'none: framework web session', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'personal_access_tokens.tokenable_id' => ['subject' => 'person', 'export' => 'none: app tokens are never exported', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'notifications.user_id' => ['subject' => 'person', 'export' => 'none: notices already sent to the person', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'notifications.person_id' => ['subject' => 'person', 'export' => 'none: notices already sent to the person', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'notifications.title' => ['subject' => 'person', 'export' => 'none: notices already sent to the person', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'notifications.body_enc' => ['subject' => 'person', 'export' => 'none: notices already sent to the person', 'erase' => 'delete', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.to_hash' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'keep_until_retention:retention.message_logs.days', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.to_masked' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'keep_until_retention:retention.message_logs.days', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.user_id' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'anonymise:user_id', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.person_id' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'anonymise:person_id', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.once_key' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'anonymise:once_key', 'owner_wp' => 'WP-08', 'implemented' => true],
        'message_logs.to_enc' => ['subject' => 'person', 'export' => 'none: delivery log; account SMS bodies carry no name (decision 42)', 'erase' => 'anonymise:to_enc', 'owner_wp' => 'WP-08', 'implemented' => true],
        'access_logs.person_id' => ['subject' => 'person', 'export' => 'none: shown on the access-log page', 'erase' => 'keep_until_retention:retention.access_logs.years', 'owner_wp' => 'WP-08', 'implemented' => true],
        'access_logs.user_id' => ['subject' => 'person', 'export' => 'none: shown on the access-log page', 'erase' => 'keep_until_retention:retention.access_logs.years', 'owner_wp' => 'WP-08', 'implemented' => true],
        'audit_logs.actor_user_id' => ['subject' => 'person', 'export' => 'none: the audit trail is operations evidence; personal values there are keyed hashes', 'erase' => 'keep_until_retention:retention.audit_logs.years', 'owner_wp' => 'WP-08', 'implemented' => true],
        'audit_logs.acting_for_person_id' => ['subject' => 'person', 'export' => 'none: the audit trail is operations evidence; personal values there are keyed hashes', 'erase' => 'keep_until_retention:retention.audit_logs.years', 'owner_wp' => 'WP-08', 'implemented' => true],
        'deletion_logs.person_id' => ['subject' => 'person', 'export' => 'none: the proof of an erasure outlives what it describes', 'erase' => 'keep_until_retention:retention.deletion_logs.years', 'owner_wp' => 'WP-08', 'implemented' => true],

        // Logins with no person (decision 31, subject user): their own work packages build the user sections.
        'doctors.user_id' => ['subject' => 'user', 'export' => 'doctors.profile', 'erase' => 'keep_until_retention:retention.doctors.years_after_leave', 'owner_wp' => 'WP-11', 'implemented' => true],
        'doctor_consent_records.given_by_user_id' => ['subject' => 'user', 'export' => 'doctors.profile', 'erase' => 'keep_tombstoned: evidence of what the doctor agreed to, append-only; it holds ids and no name', 'owner_wp' => 'WP-11', 'implemented' => true],
        // Free text about a doctor (word of the lead, 23 Dec 2026). The request itself stays for the history of the shift.
        'duty_shift_swap_requests.note' => ['subject' => 'user', 'export' => 'doctors.profile', 'erase' => 'anonymise:note', 'owner_wp' => 'WP-11', 'implemented' => true],
        'duty_shift_swap_requests.decided_reason' => ['subject' => 'user', 'export' => 'doctors.profile', 'erase' => 'anonymise:decided_reason', 'owner_wp' => 'WP-11', 'implemented' => true],
        'staff_profiles.user_id' => ['subject' => 'user', 'export' => 'staff.profile', 'erase' => 'keep_until_retention:retention.operations.years', 'owner_wp' => 'WP-25', 'implemented' => true],
        'staff_approvals.target_user_id' => ['subject' => 'user', 'export' => 'staff.profile', 'erase' => 'keep_until_retention:retention.operations.years', 'owner_wp' => 'WP-25', 'implemented' => true],
        'staff_approvals.new_phone_enc' => ['subject' => 'user', 'export' => 'none: an approval record of operations', 'erase' => 'anonymise:new_phone_enc', 'owner_wp' => 'WP-25', 'implemented' => true],
        'partner_users.user_id' => ['subject' => 'user', 'export' => 'partners.users', 'erase' => 'keep_until_retention:retention.operations.years', 'owner_wp' => 'WP-22', 'implemented' => true],

        // Later modules: the strategy proposed now, flipped by the owner work package.
        'bookings.person_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        'bookings.cancelled_by' => ['subject' => 'person', 'export' => 'none: who cancelled; the booking itself is exported', 'erase' => 'keep_tombstoned: points at the tombstoned login', 'owner_wp' => 'WP-12', 'implemented' => true],
        'booking_status_history.changed_by' => ['subject' => 'person', 'export' => 'none: who changed the status; the booking itself is exported', 'erase' => 'keep_tombstoned: points at the tombstoned login', 'owner_wp' => 'WP-12', 'implemented' => true],
        'danger_sign_checks.person_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        // Text the office types about the patient when it cancels: a name may stand in it.
        'bookings.cancel_reason' => ['subject' => 'person', 'export' => 'none: words of the office for the office; no page of the patient shows them', 'erase' => 'anonymise:cancel_reason', 'owner_wp' => 'WP-12', 'implemented' => true],
        // Text the office types about a missed consult, for the same reason. The columns that point at the staff are actor references.
        'no_show_records.override_reason' => ['subject' => 'person', 'export' => 'none: words of the office for the office; no page of the patient shows them', 'erase' => 'anonymise:override_reason', 'owner_wp' => 'WP-12', 'implemented' => true],
        // The time in the line and a missed consult, with the booking.
        'no_show_records.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        'queue_entries.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        // No key to a person: these hang on their booking. The form and the recording go when the years are over (HealthRecordRule).
        'booking_moves.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        // Why the doctor could not come is not in the copy: it is the doctor's own, and may be an illness (plan-WP-19 decision 19).
        'booking_interventions.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-19', 'implemented' => true],
        'booking_interventions.reason' => ['subject' => 'person', 'export' => 'none: words of the doctor or the office for the office; no page of the patient shows them', 'erase' => 'anonymise:reason', 'owner_wp' => 'WP-19', 'implemented' => true],
        'intake_forms.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        'voice_notes.booking_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        // plan-WP-12 decision 43: what a doctor asked for hangs on the consult it came from.
        'referrals.from_consult_id' => ['subject' => 'person', 'export' => 'booking.bookings', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-12', 'implemented' => true],
        'checkouts.person_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'checkouts.payer_user_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'invoices.person_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'patient_dues.person_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'patient_dues.payer_user_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        // No key to a person: these hang on their basket, and the account of a wallet on the login.
        'payments.checkout_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'refunds.checkout_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'ledger_accounts.owner_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Who gets the money that a second person agrees to. Whoever asked and whoever decided are actor references: the proof of the money.
        'money_approvals.beneficiary_user_id' => ['subject' => 'person', 'export' => 'none: what came of it stands with the payments, refunds and dues', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Free words of the office about a payer: a name may stand in them. They go with the account of the payer, not of the colleague.
        'payments.hold_note' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:hold_note', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Of the snapshot only its `note`; the sums and the rules in it stay.
        'refunds.rule_snapshot' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:rule_snapshot', 'owner_wp' => 'WP-13', 'implemented' => true],
        'patient_dues.waive_reason' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:waive_reason', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Where a payer is named. Why a limit of the office was changed names none and stays.
        'money_approvals.reason' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:reason', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Nobody writes it: how a line of the bank was solved stands in money_differences.note. If somebody ever does, it goes too.
        'settlement_rows.resolution_note' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:resolution_note', 'owner_wp' => 'WP-13', 'implemented' => true],
        'money_differences.note' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:note', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Free words of the payer, and of the office to the payer: a name may stand in them. They go with the account of the payer
        // (for_user_id). asked_by may be a colleague who wrote for them: that is office work and stays with the request.
        'refund_requests.asked_by' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'refund_requests.for_user_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'refund_requests.reason' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'anonymise:reason', 'owner_wp' => 'WP-13', 'implemented' => true],
        'refund_requests.answer' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'anonymise:answer', 'owner_wp' => 'WP-13', 'implemented' => true],
        // Wallet money that leaves (013020). Name and number of the account go with the login, and in any case some time after the last
        // payout (WipeOldAccountsJob); the last digits stay with the money. Why we corrected a wallet by hand is our word about the payer.
        'wallet_payouts.user_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'wallet_payouts.account_name' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'anonymise:account_name', 'owner_wp' => 'WP-13', 'implemented' => true],
        'wallet_payouts.account_enc' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'anonymise:account_enc', 'owner_wp' => 'WP-13', 'implemented' => true],
        'wallet_adjustments.user_id' => ['subject' => 'person', 'export' => 'payments.money', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-13', 'implemented' => true],
        'wallet_adjustments.reason' => ['subject' => 'person', 'export' => 'none: words of the office about the payer; no page of the patient shows them', 'erase' => 'anonymise:reason', 'owner_wp' => 'WP-13', 'implemented' => true],
        'coupon_redemptions.user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-14', 'implemented' => true],
        'perk_credits.user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_until_retention:retention.perks.years', 'owner_wp' => 'WP-14', 'implemented' => true],
        'invite_codes.user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_tombstoned: the invites of friends point at the row; the code itself becomes another one that nobody knows', 'owner_wp' => 'WP-14', 'implemented' => true],
        'invite_redemptions.invitee_user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_until_retention:retention.perks.years', 'owner_wp' => 'WP-14', 'implemented' => true],
        'loyalty_status.user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_tombstoned: the database never removes the row; its step goes and its numbers become 0', 'owner_wp' => 'WP-14', 'implemented' => true],
        'token_lots.user_id' => ['subject' => 'person', 'export' => 'perks.perks', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-14', 'implemented' => true],
        'scheduled_notifications.user_id' => ['subject' => 'person', 'export' => 'none: pending reminders', 'erase' => 'delete', 'owner_wp' => 'WP-15', 'implemented' => true],
        'scheduled_notifications.person_id' => ['subject' => 'person', 'export' => 'none: pending reminders', 'erase' => 'delete', 'owner_wp' => 'WP-15', 'implemented' => true],
        'complaints.person_id' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.complaints.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'complaints.raised_by' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.complaints.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'reviews.author_user_id' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.reviews.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'support_threads.person_id' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.support.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'support_threads.user_id' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.support.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'support_messages.sender_user_id' => ['subject' => 'person', 'export' => 'support.cases', 'erase' => 'keep_until_retention:retention.support.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'support_tasks.person_id' => ['subject' => 'person', 'export' => 'none: an operations task about the person', 'erase' => 'keep_until_retention:retention.support.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        'support_tasks.user_id' => ['subject' => 'person', 'export' => 'none: an operations task about the person', 'erase' => 'keep_until_retention:retention.support.years', 'owner_wp' => 'WP-15', 'implemented' => true],
        // The phones of our own people that are woken at night. A row goes when no value of the setting names it (Settings\AlarmPhoneNumbers).
        'alarm_phones.phone_hash' => ['subject' => 'user', 'export' => 'none: an admin put it on the list of the alarm, the row says of nobody whose it is', 'erase' => 'keep_tombstoned: an admin takes the phone off the list of the alarm, and then the row goes', 'owner_wp' => 'WP-25', 'implemented' => true],
        'alarm_phones.phone_enc' => ['subject' => 'user', 'export' => 'none: an admin put it on the list of the alarm, the row says of nobody whose it is', 'erase' => 'keep_tombstoned: an admin takes the phone off the list of the alarm, and then the row goes', 'owner_wp' => 'WP-25', 'implemented' => true],
        // Whoever wrote to the contact page typed any name and number: nobody has proved that a row is of this person.
        'contact_messages.name_enc' => ['subject' => 'person', 'export' => 'none: typed by hand on a public page, so nobody proved who wrote it', 'erase' => 'keep_until_retention:retention.contact_messages.days', 'owner_wp' => 'WP-15', 'implemented' => true],
        'contact_messages.phone_enc' => ['subject' => 'person', 'export' => 'none: typed by hand on a public page, so nobody proved who wrote it', 'erase' => 'keep_until_retention:retention.contact_messages.days', 'owner_wp' => 'WP-15', 'implemented' => true],
        'contact_messages.phone_hash' => ['subject' => 'person', 'export' => 'none: typed by hand on a public page, so nobody proved who wrote it', 'erase' => 'keep_until_retention:retention.contact_messages.days', 'owner_wp' => 'WP-15', 'implemented' => true],
        'contact_messages.email_enc' => ['subject' => 'person', 'export' => 'none: typed by hand on a public page, so nobody proved who wrote it', 'erase' => 'keep_until_retention:retention.contact_messages.days', 'owner_wp' => 'WP-15', 'implemented' => true],
        'contact_messages.body_enc' => ['subject' => 'person', 'export' => 'none: typed by hand on a public page, so nobody proved who wrote it', 'erase' => 'keep_until_retention:retention.contact_messages.days', 'owner_wp' => 'WP-15', 'implemented' => true],
        'consults.person_id' => ['subject' => 'person', 'export' => 'calls.consults', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-16', 'implemented' => true],
        'call_invites.invited_user_id' => ['subject' => 'person', 'export' => 'calls.consults', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-16', 'implemented' => true],
        'call_invites.phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'anonymise:phone_hash', 'owner_wp' => 'WP-16', 'implemented' => true],
        'call_invites.phone_last3' => ['subject' => 'person', 'export' => 'none: the number of somebody else who was invited', 'erase' => 'anonymise:phone_last3', 'owner_wp' => 'WP-16', 'implemented' => true],
        'call_messages.sender_user_id' => ['subject' => 'person', 'export' => 'calls.consults', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-16', 'implemented' => true],
        'call_participants.user_id' => ['subject' => 'person', 'export' => 'calls.consults', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-16', 'implemented' => true],
        // Free words in which a name may stand. The bare rows stay with the recording and go with it.
        'recording_requests.reason_enc' => ['subject' => 'person', 'export' => 'calls.consults', 'erase' => 'anonymise:reason_enc', 'owner_wp' => 'WP-16', 'implemented' => true],
        'recording_requests.decision_reason' => ['subject' => 'person', 'export' => 'none: words of the office for the office; no page of the patient shows them', 'erase' => 'anonymise:decision_reason', 'owner_wp' => 'WP-16', 'implemented' => true],
        'quality_reviews.comments_enc' => ['subject' => 'person', 'export' => 'none: words of a medical lead about the work of the doctor; no page of the patient shows them', 'erase' => 'anonymise:comments_enc', 'owner_wp' => 'WP-16', 'implemented' => true],
        // The reason that staff typed stays in this log, which nobody can change: without it a viewing proves nothing.
        'recording_access_logs.user_id' => ['subject' => 'person', 'export' => 'none: who watched a recording and why, operations evidence', 'erase' => 'keep_until_retention:retention.recordings.years', 'owner_wp' => 'WP-16', 'implemented' => true],
        'prescriptions.person_id' => ['subject' => 'person', 'export' => 'prescriptions.prescriptions', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-17', 'implemented' => true],
        'medication_reminders.person_id' => ['subject' => 'person', 'export' => 'prescriptions.prescriptions', 'erase' => 'delete', 'owner_wp' => 'WP-17', 'implemented' => true],
        'vault_items.person_id' => ['subject' => 'person', 'export' => 'vault.items', 'erase' => 'keep_tombstoned: clinical items stay restricted until retention; the person\'s own uploads are emptied and their files deleted', 'owner_wp' => 'WP-18', 'implemented' => true],
        'observations.person_id' => ['subject' => 'person', 'export' => 'vault.items', 'erase' => 'keep_tombstoned: values a doctor or a lab wrote and values that raised an alert stay restricted until retention; values the person typed, and values the machine read out of a paper that is emptied, are deleted', 'owner_wp' => 'WP-18', 'implemented' => true],
        'timeline_entries.person_id' => ['subject' => 'person', 'export' => 'vault.items', 'erase' => 'keep_tombstoned: entries of kept items stay restricted until retention; entries of deleted uploads are deleted', 'owner_wp' => 'WP-18', 'implemented' => true],
        'files.owner_person_id' => ['subject' => 'person', 'export' => 'vault.items', 'erase' => 'keep_tombstoned: clinical items stay restricted until retention; the person\'s own uploads are emptied and their files deleted', 'owner_wp' => 'WP-18', 'implemented' => true],
        // The same person once more, from the end of the health record until the content of the file is gone.
        'files.ended_person_id' => ['subject' => 'person', 'export' => 'none: the file belongs to a record that has ended', 'erase' => 'keep_tombstoned: the content goes with the next run, the row stays without a name', 'owner_wp' => 'WP-25', 'implemented' => true],
        'upload_sessions.person_id' => ['subject' => 'person', 'export' => 'none: unfinished uploads', 'erase' => 'delete', 'owner_wp' => 'WP-18', 'implemented' => true],
        'upload_sessions.user_id' => ['subject' => 'person', 'export' => 'none: unfinished uploads', 'erase' => 'delete', 'owner_wp' => 'WP-18', 'implemented' => true],
        'doctor_chats.person_id' => ['subject' => 'person', 'export' => 'doctors.chats', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-19', 'implemented' => true],
        'doctor_chat_messages.sender_user_id' => ['subject' => 'person', 'export' => 'doctors.chats', 'erase' => 'keep_until_retention:retention.health_records.years_after_last_activity', 'owner_wp' => 'WP-19', 'implemented' => true],
        'emergency_accesses.person_id' => ['subject' => 'person', 'export' => 'none: shown on the access-log page', 'erase' => 'keep_until_retention:retention.access_logs.years', 'owner_wp' => 'WP-19', 'implemented' => true],
        'emergency_accesses.review_note_enc' => ['subject' => 'person', 'export' => 'none: words of the office about the work of the doctor', 'erase' => 'keep_until_retention:retention.access_logs.years', 'owner_wp' => 'WP-19', 'implemented' => true],
        // With them go the lines of `transcript_segments`, the text of the calls, which hang on the consult.
        'ai_drafts.person_id' => ['subject' => 'person', 'export' => 'ai.drafts', 'erase' => 'anonymise:content_enc', 'owner_wp' => 'WP-20', 'implemented' => true],
        'ai_chat_sessions.person_id' => ['subject' => 'person', 'export' => 'ai.chats', 'erase' => 'keep_until_retention:retention.ai_chat.days', 'owner_wp' => 'WP-21', 'implemented' => true],
        'ai_chat_sessions.user_id' => ['subject' => 'person', 'export' => 'ai.chats', 'erase' => 'keep_until_retention:retention.ai_chat.days', 'owner_wp' => 'WP-21', 'implemented' => true],
        'service_orders.person_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => true],
        'service_orders.address_enc' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'anonymise:address_enc', 'owner_wp' => 'WP-22', 'implemented' => true],
        'service_orders.visitor_name_enc' => ['subject' => 'person', 'export' => 'none: the name of a helper of the partner, not of the patient', 'erase' => 'anonymise:visitor_name_enc', 'owner_wp' => 'WP-22', 'implemented' => true],
        'service_orders.visitor_phone_enc' => ['subject' => 'person', 'export' => 'none: the phone of a helper of the partner, not of the patient', 'erase' => 'anonymise:visitor_phone_enc', 'owner_wp' => 'WP-22', 'implemented' => true],
        'service_orders.upazila_id' => ['subject' => 'person', 'export' => 'none: the area of the address, which is exported', 'erase' => 'anonymise:upazila_id', 'owner_wp' => 'WP-22', 'implemented' => true],
        // What was ordered says what somebody feared: the sums of the line stay, its words and the way to the price list go.
        'service_order_items.name_snapshot' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'anonymise:name_snapshot', 'owner_wp' => 'WP-22', 'implemented' => true],
        'service_order_events.order_id' => ['subject' => 'person', 'export' => 'none: the steps of the order; how it ended is exported', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => true],
        'package_purchases.person_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: packages are sold in a later release'],
        'plan_members.person_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: plans are sold in a later release'],
        'plan_subscriptions.holder_user_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: plans are sold in a later release'],
        'insurance_claims.person_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: claims are sent in a later release'],
        'entitlement_usages.person_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'keep_until_retention:retention.finance.years', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: packages and plans are sold in a later release'],
        'bionic_links.user_id' => ['subject' => 'person', 'export' => 'services.orders', 'erase' => 'delete', 'owner_wp' => 'WP-22', 'implemented' => false, 'later' => 'nothing writes here: the link to an account of the shop is built in a later release'],
        'health_video_events.user_id' => ['subject' => 'user', 'export' => 'none: always empty, a view is never written with a person', 'erase' => 'keep_until_retention:retention.video_events.days', 'owner_wp' => 'WP-23', 'implemented' => true],
        'health_video_reports.reporter_user_id' => ['subject' => 'user', 'export' => 'education.videos', 'erase' => 'keep_tombstoned: points at the tombstoned login; the report is about a video', 'owner_wp' => 'WP-23', 'implemented' => true],
        'assist_sessions.person_id' => ['subject' => 'person', 'export' => 'none: an operations record of a health worker\'s help', 'erase' => 'keep_until_retention:retention.operations.years', 'owner_wp' => 'WP-24', 'implemented' => true],
        'assist_sessions.phone_hash' => ['subject' => 'person', 'export' => 'none: a keyed hash, it names nobody by itself', 'erase' => 'keep_until_retention:retention.operations.years', 'owner_wp' => 'WP-24', 'implemented' => true],
        // What was reported, found and done stays with its row, sealed, for the years: a deletion empties the person and the login, not the
        // case. The database fills in the patient of the consult; one without a consult and without a patient says of nobody whose it is.
        'incidents.person_id' => ['subject' => 'person', 'export' => 'none: an operations record', 'erase' => 'keep_until_retention:retention.incidents.years', 'owner_wp' => 'WP-24', 'implemented' => true],
        'incident_events.incident_id' => ['subject' => 'person', 'export' => 'none: the steps of the inquiry', 'erase' => 'keep_until_retention:retention.incidents.years', 'owner_wp' => 'WP-24', 'implemented' => true],
        // Handled although the page is WP-25's: an erasure keeps it, and foundation.security says so in the outcome (review W8F2, H1).
        // The years count from the day it was last seen or decided, whichever is later; an open one stays until somebody has decided it.
        'fraud_signals.subject_id' => ['subject' => 'person', 'export' => 'none: fraud review evidence', 'erase' => 'keep_until_retention:retention.fraud_signals.years', 'owner_wp' => 'WP-25', 'implemented' => true],
    ],

    'actor_reference' => [
        'access_grants.granted_by', 'account_invitations.invited_by', 'assist_sessions.health_worker_user_id',
        'booking_interventions.acted_by_user_id', 'booking_moves.moved_by', 'bookings.assisted_by_user_id', 'bookings.booked_by_user_id', 'bookings.doctor_out_called_by', 'call_invites.invited_by', 'call_rings.rung_by', 'call_sessions.decided_by',
        'caregiver_links.ended_by', 'caregiver_links.invited_by', 'cms_entry_versions.edited_by',
        'complaint_events.by_user_id', 'complaint_statements.asked_by',
        // Our own people and what they did. Whom of us a complaint is about stays with the complaint, for its years.
        'complaints.about_user_id', 'complaints.assigned_to', 'complaints.urgent_seen_by', 'consent_documents.published_by',
        'contact_messages.assigned_to', 'contact_messages.done_by', 'contact_messages.urgent_seen_by',
        'consent_records.given_by_user_id', 'consults.assisted_by_user_id', 'consults.closed_by', 'coupons.created_by', 'coupons.switched_on_by', 'critical_alerts.outcome_by',
        'danger_sign_checks.checked_by_user_id', 'data_rights_requests.accepted_by', 'data_rights_requests.assigned_to', 'data_rights_requests.requested_by',
        'device_sessions.revoked_by', 'doctor_approval_reviews.reviewer_id', 'doctor_credentials.verified_by',
        // An offer goes with its doctor, whoever made it (plan-WP-11 decision 58).
        'doctor_fee_offers.answered_by', 'doctor_fee_offers.fee_withdrawn_by', 'doctor_fee_offers.made_by', 'doctor_status_history.changed_by',
        'doctors.approved_by', 'doctors.phone_changed_by', 'doctors.retention_override_by', 'doctors.second_step_reset_by',
        'duty_shift_swap_requests.decided_by', 'duty_shift_swap_requests.requested_by', 'duty_shifts.cancelled_by', 'duty_shifts.created_by',
        'duty_shifts.published_by', 'duty_status_events.changed_by', 'emergency_accesses.reviewed_by', 'emergency_accesses.user_id',
        'export_jobs.requested_by', 'fee_schedules.created_by', 'files.uploaded_by', 'fraud_signals.reviewed_by',
        // Staff and doctors who acted on a video (plan-WP-23 decision 30). A doctor's promises are exported with the videos. An upload
        // whose video is deleted keeps its size and times until the month is over, then EndOldUploadsJob deletes it.
        'health_video_reports.handled_by', 'health_video_reviews.reviewer_id', 'health_video_runs.ended_by',
        'health_video_statements.user_id', 'health_video_uploads.user_id', 'health_videos.reviewed_by', 'health_videos.unpublished_by',
        'health_videos.uploaded_by', 'incident_events.by_user_id', 'incidents.investigator_id', 'incidents.reported_by',
        'ingredient_decisions.asked_by', 'ingredient_decisions.decided_by',
        'intake_forms.submitted_by', 'journal_entries.created_by', 'legal_holds.placed_by', 'legal_holds.released_by',
        'medication_reminders.paused_by', 'medicine_import_batches.imported_by', 'medicine_interactions.confirmed_by',
        'medicine_interactions.end_confirmed_by', 'medicine_interactions.ended_by', 'medicine_interactions.entered_by',
        'money_approvals.decided_by', 'money_approvals.requested_by', 'money_differences.solved_by', 'no_show_records.overridden_by',
        'notification_templates.edited_by', 'observations.entered_by', 'patient_dues.waived_by', 'payout_holds.lifted_by', 'payout_holds.opened_by', 'payout_items.marked_by', 'payout_runs.approved_by',
        'payout_runs.created_by', 'otp_codes.asked_by_user_id', 'person_allergies.recorded_by', 'person_conditions.recorded_by', 'person_identities.verified_by',
        'persons.created_by', 'phone_change_requests.approved_by', 'phone_change_requests.checked_by',
        'prescription_change_watch.opened_by', 'prescription_private_conflicts.read_by', 'prescription_shares.shared_by', 'prescription_starts.said_by',
        'prescription_versions.cancelled_by', 'quality_reviews.reviewer_id', 'queue_entries.offered_by', 'recording_mode_rules.set_by',
        'recording_requests.approved_by', 'recording_requests.delivered_by', 'recording_requests.requested_by', 'refunds.approved_by', 'refunds.requested_by',
        'retention_runs.released_by', 'reviews.moderated_by', 'rule_set_contributors.user_id', 'rule_sets.created_by', 'rule_sets.published_by',
        'rule_sets.reviewed_by', 'schedule_exceptions.created_by', 'service_order_events.by_user_id', 'service_orders.ordered_by',
        'setting_changes.changed_by', 'settings.updated_by', 'settlement_imports.imported_by',
        'settlement_rows.resolved_by', 'staff_approvals.decided_by', 'staff_approvals.requested_by',
        'staff_profiles.created_by', 'staff_profiles.updated_by', 'support_tasks.assigned_to',
        'support_tasks.done_by', 'support_threads.assigned_to', 'support_threads.urgent_seen_by', 'token_earn_rules.created_by', 'user_roles.granted_by',
        'user_two_factor.enrol_opened_by', 'vault_items.uploaded_by', 'wallet_adjustments.agreed_by', 'wallet_adjustments.made_by',
        'withdrawal_requests.decided_by',
        // Which admin has seen an alarm of the watch, and whom it told: work of our own people, gone with the alarm after its days.
        'service_alarm_notices.user_id', 'service_alarms.seen_by',
    ],

    'identifying_columns' => [
        'account_invitations.phone_hash', 'account_invitations.phone_last3', 'call_invites.phone_hash', 'call_invites.phone_last3', 'phone_change_requests.old_phone_hash',
        'phone_change_requests.new_phone_hash', 'phone_change_requests.new_phone_enc', 'otp_codes.phone_hash',
        'auth_events.phone_hash', 'family_groups.name', 'notifications.title', 'notifications.body_enc',
        'data_rights_requests.details_enc', 'data_rights_requests.outcome_enc', 'sessions.payload',
        'staff_approvals.new_phone_enc', 'message_logs.to_hash', 'message_logs.to_masked', 'message_logs.to_enc',
        'duty_shift_swap_requests.note', 'duty_shift_swap_requests.decided_reason', 'bookings.cancel_reason', 'no_show_records.override_reason',
        'refund_requests.reason', 'refund_requests.answer', 'booking_interventions.reason',
        'recording_requests.reason_enc', 'recording_requests.decision_reason', 'quality_reviews.comments_enc',
        'alarm_phones.phone_hash', 'alarm_phones.phone_enc',
        'payments.hold_note', 'refunds.rule_snapshot', 'patient_dues.waive_reason', 'money_approvals.reason', 'money_differences.note', 'settlement_rows.resolution_note',
        'service_orders.address_enc', 'service_orders.visitor_name_enc', 'service_orders.visitor_phone_enc',
        'contact_messages.name_enc', 'contact_messages.phone_enc', 'contact_messages.phone_hash', 'contact_messages.email_enc', 'contact_messages.body_enc',
        'wallet_payouts.account_name', 'wallet_payouts.account_enc', 'wallet_adjustments.reason',
    ],
];
