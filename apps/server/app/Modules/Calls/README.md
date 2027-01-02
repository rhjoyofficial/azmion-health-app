# Calls module (M05)

Consults, call sessions, participants, invites, drops, quality stats, in-call chat and recordings (spec/02 section 6). WP-04 built the tables and plain models; WP-16a built the call itself, WP-16b brings the recording.

## What the database already enforces (WP-04)

- A consult names its booking's patient and doctor (composite FKs to `bookings`). Passing the booking to another doctor carries the consult along (`ON UPDATE CASCADE`), but only while the consult is `pending_payment` or `waiting`, and never once a prescription exists (plan-WP-04 decision 4, R4).
- `consults.doctor_id` is NULL while an instant booking waits (decision 5). When the booking gets its first doctor the consult keeps NULL: the assign Action (WP-12) sets the same doctor on the consult in the same transaction.
- A started call needs the patient's own consent record (composite FK to `consent_records`).
- `call_messages` is append-only, with one door: `sample:reset` may delete the lines beside the consult of a sample person (2026_12_30_016100); `recording_access_logs` is append-only except `ended_at`, written once.
- `call_quality_stats` is partitioned monthly on `minute` (one row per participant per whole UTC minute, no FKs); the `core:partitions` job keeps months ahead.

## How a call runs (WP-16a)

- **Who may come in** is one question in one place: `Support/MayEnter`. A controller asks `CallRequest::of()`. Every write asks a second time behind its lock, on the locked row, and goes by that role: the doctor may have changed in between. Every new token asks again, so whoever lost the right stays out at the next one (20 minutes at most).
- **The browser is not believed.** `Jobs/LookAtRoomsJob` asks the call server every 15 seconds who is there (`Actions/Room/LookAtRoom`); its notices (`/webhooks/livekit`) and the word of a browser (`/published`, `/leave`) only start such a look earlier.
- **Nobody hears the other before the gate is open** (`call_sessions.gate_opened_at`): both are there, the consent stands, the doctor pressed "Start". Rights in the room are given by `Support/RightsNow` alone.
- **"A doctor now"** has no slot: the call begins with the yes of the doctor, and `CallBooking` locks and ends it through `PatientLine`. When the patient goes back into the line, `GiveConsultDoctor` takes the first doctor out of the room and their "Start" away.
- **A doctor who acts for the patient** holds no call with them (`Support/OwnDoctor`, plan-WP-12 decision 50). It is asked at every place, at "Start" and at the gate until the call has begun, never after it; then the consult is called off and all is paid back. Nobody is told why but the office, in the audit log (`call.called_off`).
- **Every end** goes through `Support/FinishConsult`, with the outcome the money needs. It also tells `Payments/Contracts/ConsultFinal`, which writes one waiting row for tokens and loyalty (WP-14a). Nobody answered in time: the office decides (`Jobs/DecideOverdueJob`).
- **Breaks** (`Support/Breaks`): gone for `calls.reconnect_seconds`, then a `call_drops` row and the held time.
- **The bell** (`Support/RingPatient`): in the app at once, by SMS after `calls.sms_fallback_seconds` while the doctor still waits in the open room.
- **Beside the call** (chat, papers): `Support/BesideTheCall` is the one place that says who reads and writes when. The lines are stored sealed; the live line carries an id alone. A paper is an item of the record of the patient: `Actions/Papers/KeepPaper` asks the rights under the locks and the Vault writes it (`KeepConsultPaper`), and `Actions/Papers/ReadPapers` says who sees it.
- **A guest** comes with a code of six digits (`Actions/Invite`): it stands as a keyed hash, dies with the fifth wrong try, after its minutes and with its first use.
- **The number somebody was invited with** goes `calls.invite_number_days` after the consult was closed (`Jobs/ForgetInvitedNumbersJob`, every night).
- **The numbers of the line** come once a minute from each browser (`Actions/Numbers/KeepMinute`) and are summed up when the consult ends (`SumUpNumbers`).
- **The office** reads the consults of a day and answers what waits (`Actions/Office`); no page of it names a patient.
- **Data rights:** `DataRights/CallSection` (copy and deletion) and `OpenCallBlocker` (nobody is deleted out of a call that runs or waits for the office).
- **The call server** is asked through `Support/LiveKit/CallServer` alone. It learns ids, never a name. `Support/CallsCheck` (health check `calls_look`) says when our own look stands still.
- **Switches:** `calls.enabled`, and outside `local` and `testing` or without the sample mode nobody gets a token (`Support/PracticeLock`).
- **To the other modules:** `CallTablePresence` (who was there, for the no-show rule), `DoctorOfConsult` (whose doctor reads a person), `WayToCall` (the address of the call on the page of a booking).

## How a call is recorded (WP-16b)

- **One recorder job for each voice and each picture**, in pieces of `recordings.piece_minutes`; two pieces overlap by 5 seconds. `Actions/Recording/KeepRecording` runs with every look and makes the recorder (`Support/LiveKit/Recorder`) fit the room: whatever went wrong is made good by the next look, 15 seconds later.
- **The gate waits for the recorder.** `Support/WhyOpen` names the reason it opens. After `recordings.wait_seconds`, or at once when the disk is full, the doctor may begin without a recording (`Actions/Room/BeginWithoutRecording`), and the office is told.
- **Both pages say what is true** (`Support/RecordingShown`), from our rows alone. "AI is listening" stands there only when the office has switched `ai.indicator` on and the AI really gets this recording (`Contracts/AiInCall`, answered by the module AI).
- **A clear file lives for minutes.** The recorder writes into the bucket `intake` with a key that may only write. `Jobs/SealTrackJob` seals the file into `recordings`, opens it once to check, then deletes the clear one. `Jobs/BringBackupInJob` does the same every minute for whatever came late, and gives up what never came.
- **For other modules:** `Events/RecordingPieceSealed` for each sealed piece, `Events/RecordingFinished` when the recording is settled (`ready`, `partial` or `failed`).
- **Health check `recordings`:** no room on the disk, a recorder that does not begin, pieces that do not come.
- **Queue:** `recordings`, with workers of its own.

Tests against a real call server: group `livekit` (`tests/Feature/Calls/RemovedTest.php`, needs `LIVEKIT_TEST_URL`, `LIVEKIT_TEST_METRICS`, `LIVEKIT_TEST_SECRET`) and two browsers in one call (`scripts/call-journeys.sh`).

## For later work packages

- The end of a consult belongs to WP-17: `Actions/WriteConsultEnd` is called by `ConsultClosing` of the Prescriptions module and by nobody else, inside a transaction that holds booking and consult. `Support/ConsultStates` gives a consult as plain values to a module that may not use these models; it asks nobody's right.
- `call_drops.refund_id` and `support_task_id` get their FKs in migration 001100 (lead).
- WP-24: a health worker comes into the call of a consult that was booked with help, while their session with the patient is open (`Support/MayEnter`, role `health_worker`, `routes/hw-call.php`). They count as the side of the patient, who sits beside them. No chat, no papers, no guests, no bell; and never as the doctor of the consult under another login.

## What goes after its time (plan-WP-25)

`Retention\OldCallQuality` and `OldRecordingViews` (as long as a recording itself) are rules of the nightly deletion (`app/Core/README.md`, `DataRights\Retention`). The guard of `recording_access_logs` has a door for them. The messages of a call go with the whole health record (`DataRights\CallRecord`).
