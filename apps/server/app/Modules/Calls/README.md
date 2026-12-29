# Calls module (M05)

Consults, call sessions, participants, invites, drops, quality stats, in-call chat and recordings (spec/02 section 6). WP-04 built the tables and plain models; Actions, Policies and routes come with the call work packages.

## What the database already enforces (WP-04)

- A consult names its booking's patient and doctor (composite FKs to `bookings`). Passing the booking to another doctor carries the consult along (`ON UPDATE CASCADE`), but only while the consult is `pending_payment` or `waiting`, and never once a prescription exists (plan-WP-04 decision 4, R4).
- `consults.doctor_id` is NULL while an instant booking waits (decision 5). When the booking gets its first doctor the consult keeps NULL: the assign Action (WP-12) sets the same doctor on the consult in the same transaction.
- A started call needs the patient's own consent record (composite FK to `consent_records`).
- `call_messages` is append-only; `recording_access_logs` is append-only except `ended_at`, written once.
- `call_quality_stats` is partitioned monthly on `minute` (one row per participant per whole UTC minute, no FKs); the `core:partitions` job keeps months ahead.

## For later work packages

- The end of a consult belongs to WP-17: `Actions/WriteConsultEnd` is called by `ConsultClosing` of the Prescriptions module and by nobody else, inside a transaction that holds booking and consult. `Support/ConsultStates` gives a consult as plain values to a module that may not use these models; it asks nobody's right.
- `call_drops.refund_id` and `support_task_id` get their FKs in migration 001100 (lead).
- The invite code is stored as a SHA-256 (`code_hash`, 32 bytes); a short code needs attempt limits in the invite Action.
