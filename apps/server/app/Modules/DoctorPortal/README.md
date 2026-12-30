# DoctorPortal module (M10)

The doctor console data (spec/02 section 11): templates, favourite medicines, doctor-reviewed chats and their messages, SOAP notes, emergency cancel / pass / reschedule with the fee difference (CR-08), and daily stats. WP-05 built the tables, WP-19a the working place of the doctor.

## What the database already refuses

- `doctor_chat_messages` is append-only (UPDATE, DELETE, TRUNCATE refused); a chat with history cannot be deleted. A doctor reply carries the name and BMDC number.
- `doctor_chats`: a chat with a fee is born `awaiting_payment` and reaches `waiting` only with its checkout paid or free (RT-47); `closed` and `expired` are final; person, origin, consult, fee and checkout never change. A report follow-up names a consult of the same patient, and the checkout's purpose is the chat (composite FKs).
- `consult_notes`: created unsigned, signed by an update by the consult's own doctor; a signed note never changes and is never deleted; one unsigned version per consult; TRUNCATE refused.
- `booking_interventions`: written by the booking's doctor at that moment; a dearer pass waits for the patient (pending -> accepted, declined or lapsed, final after); one pending decision per booking; each settlement names its due, checkout or refund; key columns never change, links are set once; never deleted.
- `doctor_daily_stats` (no model, keyed by doctor and day): counts and earnings never negative.

## What stands here (WP-19a)

- **Workspace** `/console/consults/{consult}/work`: call, patient, notes and prescription on one page. It carries the headers of a call page, so every `router.reload` in it names its props (`only`); a full load would end the call.
- **Who may what** (`Support/WorkAccess`): asked by the consult at every call. The own consult opens the workspace; the record of the patient opens only by the rules of the booking (window, consent after a pass, a person who is switched off).
- **Notes** (`Actions/Notes`): saved with a version, signed by whoever closes the consult (`LockNotes`), corrected afterwards with a reason as a new version.
- **History** (`Actions/History/ReadPatientHistory`): the one reader. One line in the access log for each opening; what the person hides is never read and never counted.
- **Today** (`Actions/Day/ReadMyDay`): the home page of the console, asked every ten seconds, so it writes nothing.
- **Templates and favourites** (`Actions/Templates`): of one doctor, no patient in them. A medicine that left the list is named and not taken.
- **Chats** (`Actions/Chats`): a waiting chat shows no name and no word; one doctor on the running shift takes it; it goes back by the doctor, by the supervisor with a reason, or when the shift is over (`GiveBackChatsJob`). `report_followup` has a page of its own (WP-17). `DoctorChatAnswered` is for WP-21.
- **Numbers** (`Support/DayNumbers`): `DailyStatsJob` writes the last three days anew at 01:30; today is counted live. Money is stored for the reports of WP-24 and shown on no page of the doctor. Stars only from `reports.min_cell_size` ratings on.
- **Left open by a doctor** (`Actions/Office/ReadUnfinished`): the list a supervisor closes consults from; the press is the door of WP-17.

## For the feature work packages

- `dues.max_open_taka` and "decision due never after the slot start" are checked in the pass Action (WP-13).
