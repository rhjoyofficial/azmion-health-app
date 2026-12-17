# DoctorPortal module (M10)

The doctor console data (spec/02 section 11): templates, favourite medicines, doctor-reviewed chats and their messages, SOAP notes, emergency cancel / pass / reschedule with the fee difference (CR-08), and daily stats. WP-05 built the tables and plain models; Actions, Policies and routes come with the feature work packages.

## What the database already refuses

- `doctor_chat_messages` is append-only (UPDATE, DELETE, TRUNCATE refused); a chat with history cannot be deleted. A doctor reply carries the name and BMDC number.
- `doctor_chats`: a chat with a fee is born `awaiting_payment` and reaches `waiting` only with its checkout paid or free (RT-47); `closed` and `expired` are final; person, origin, consult, fee and checkout never change. A report follow-up names a consult of the same patient, and the checkout's purpose is the chat (composite FKs).
- `consult_notes`: created unsigned, signed by an update by the consult's own doctor; a signed note never changes and is never deleted; one unsigned version per consult; TRUNCATE refused.
- `booking_interventions`: written by the booking's doctor at that moment; a dearer pass waits for the patient (pending -> accepted, declined or lapsed, final after); one pending decision per booking; each settlement names its due, checkout or refund; key columns never change, links are set once; never deleted.
- `doctor_daily_stats` (no model, keyed by doctor and day): counts and earnings never negative.

## For the feature work packages

- `dues.max_open_taka` and "decision due never after the slot start" are checked in the pass Action (WP-13).
- `doctor_daily_stats` is written by a job with plain upserts.
