# verify W8F2: the end of an account deletion (plan-WP-08 decisions 31, 33, 34, 51; row F2)

STATE 23 Dec: code repaired after review-W8F2, NOT RUN. Checked so far: `php -l`, imports, the patches apply, the name rule tried on 23 cases outside the framework. No Pest, Larastan or Pint result exists for this version.

## The row report: every table that holds something of a person
Compared with the live schema by ErasureTest "names in the outcome every table..."; a planted table makes it red ("goes red for a table a later part adds...").

Deleted (one log row a record): person_identities; person_allergies and person_conditions the family wrote; privacy_rules of the person; account_invitations to or about the person; phone_change_requests (but a completed one inside the reuse block); idempotency_keys; notifications of the person, about the person, and of OTHER people that name the person (L11 of RW8A-SEC: caregiver notices and family names); device_sessions, sessions, personal_access_tokens, auth_tickets, otp_codes (TombstoneLogin; sessions and tokens have no uuid, so no log row); export files and the ID photo of a number move together with its phone_change_evidence row (DeleteErasedFilesJob, after the commit; when that job is lost or gives up, PruneExportsJob and PurgePhoneMoveEvidenceJob find them again, and operations and the admins are told).

Emptied: persons (name, birth date, upazila, blood group), users (number, hash, frozen hash, email, PIN), user_two_factor secrets, data_rights_requests.details_enc and outcome_enc (all but the outcome of the deletion itself), phone_change_requests.new_phone_enc and check_note, phone_change_evidence.request_id (until the file job deletes the row), family_groups.name (also of a family once held, when nobody typed its name).

Kept, and the plan line that keeps it:
- consent_records: decision 31 (map row, retention.consent_records.years_after_close).
- care entries of a doctor in person_allergies, person_conditions: decision 33, BR-13.
- family_members, caregiver_links, access_grants, user_roles: decisions 31 and 33 (ended rows, who managed whom).
- data_rights_requests, export_jobs rows: decision 33 (R20), their retention keys.
- legal_holds (released; on the person or on a consult of theirs): decisions 31 and 34.
- fraud_signals about the person or the login: decision 31, retention.fraud_signals.years. A word and counts, no name.
- auth_events, message_logs, access_logs, audit_logs, deletion_logs: decisions 31 and 33, their retention keys.
- account_invitations the person sent (another person's number, cancelled) and a completed number move inside the reuse block (keyed hashes): decision 33 (R20).
- money rows: not WP-08's. Their map rows are `implemented false`, so a person who has one is NOT erased (`unhandled_<table>`) until their work package brings its rule.

"Until retention" is a promise only: today NO job deletes message_logs, access_logs, audit_logs, fraud_signals or data_rights_requests when their years are over. Until one is built they stay for ever.

What the code cannot find: a former first name that somebody TYPED into a family name. Former names are stored nowhere.

## Staff notes that stay as typed (L8)
Columns: audit_logs.reason, legal_holds.reason, legal_holds.release_reason. Forms that write them about a patient and need the hint "write no name here":
- /admin/accounts lookup: the reason to search, to lock, to unlock, to lock for a return (freeze link), to sign out all devices (AccountSearchRequest, WrittenReasonRequest). Also the API lock (LockAccountRequest).
- number move: the reason of the check, of the approve, of the refuse (CheckNumberMoveRequest, ApproveNumberMoveRequest, WrittenReasonRequest). The NOTE of the check is emptied at the erasure.
- data requests: the reason to open one for somebody (OpenDataRequestRequest). Note and outcome (WorkDataRequestRequest) are emptied, but stay while the account lives.
- legal holds: place and release (PlaceLegalHoldRequest, ReleaseLegalHoldRequest).
- consent log: the reason to search for a person (ConsentLogSearchRequest).
- undo of an accept (F1): has the hint already by decision 51.
Forms about staff, roles, settings, areas, brand, pages and texts are not about a patient.

## The real person-data map: which rows still block a deletion (H1)
After out/W8F2-1 every row of WP-08 is `implemented`, and so is fraud_signals.subject_id (kept, named in the outcome). A deletion stops with `unhandled_<table>` only when the person HAS a row in one of these; each opens with its work package:
- WP-12: booking_status_history, bookings (cancelled_by, person_id), danger_sign_checks
- WP-13: checkouts, invoices, patient_dues
- WP-14: coupon_redemptions, invite_codes, invite_redemptions, loyalty_status, token_lots
- WP-15: complaints, reviews, scheduled_notifications, support_messages, support_tasks, support_threads
- WP-16: call_invites, call_messages, call_participants, consults, recording_access_logs
- WP-17: medication_reminders, prescriptions
- WP-18: files (only live ones outside the bucket exports), observations, timeline_entries, upload_sessions, vault_items
- WP-19: doctor_chat_messages, doctor_chats, emergency_accesses
- WP-20: ai_drafts
- WP-21: ai_chat_sessions
- WP-22: bionic_links, entitlement_usages, insurance_claims, package_purchases, plan_members, plan_subscriptions, service_orders
- WP-23: health_video_events, health_video_reports
- WP-24: assist_sessions, incidents
A patient of today, who has only a WP-08 account, a family, copies and number moves, is in none of them: DeletionRealMapTest runs that way from the export to the erasure without everythingIsBuilt() (not run yet).

## What must go in together
The code needs patches 1, 2, 4 and 5 in the same merge. Without 4 the erasure of a person with an answered request fails at the trigger and stops with `failed`: nothing is erased, but nobody gets through either. Without 2 the last text and the alert to staff are only reported. Without 5 no stopped request is ever looked at again. Patch 3 goes on F1's tree. Patch 7 corrects one pushed assertion that contradicts decision 51 (the stop word is stored hashed, because `open_critical_alert` says something about health). Patch 6 is the plan text.
