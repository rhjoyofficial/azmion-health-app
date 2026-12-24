# Plan: WP-16 Calls (video and sound, recording, replay, quality review)

- Change id: 0001-health-app-build, WP-16 (reads build-readiness.md line 106; requirements.md FR-CALL-01 to 12, FR-ACC-04, 05, 07, 18, FR-DOC-07, FR-ADM-05, BR-06, BR-07, DR-05, DR-07, DR-08, DR-23, CR-07, CR-10, NFR-04; spec/01 to 06 and 08; plan-WP-12.md; plan-WP-23.md)
- Status: WRITTEN 24 Dec 2026, for review R1. No code.
- Code read: branch `plan/wp-12` at 3a18d406, paths under `apps/server`; the playing in pieces (`playLink`, `play`) on `wp/12-r4-join`. WP-12 is a plan today, not code: what this plan takes from it stands in "Interfaces".
- Measured on 24 Dec 2026 with LiveKit 1.14.1 and Egress 1.16.0 in containers of our own, with made-up pictures (see "Measured").
- Branch for the build: `wp/16-calls`, after WP-12 is on `main`.
- Size: L. **Two pull requests: 16a the call, 16b the recording** (with the spoken consent, which needs the recorder, replay, requests and quality review). 16a alone is for practice only: no real consult before 16b.

## What you get at the end (plain words)

**The patient joins.** Ten minutes before the time a button "Join" appears. The page asks for the camera and the microphone and shows the own picture. The network is tried out. If the camera does not work, the patient can talk without a picture. Without a microphone there is no call, and the page shows how to switch it on, for this phone.

**The doctor calls.** The doctor reads the form and presses "Start". If the patient is already waiting, they see each other within a few seconds. If not, the patient's page rings. After 30 seconds without an answer the patient gets an SMS (as soon as our SMS service is live).

**Who is speaking.** The patient sees the doctor's name, degree and BMDC number. The doctor sees the patient's name, age and sex, and everybody who is in the call. Nobody can be in the call without being shown. A supervisor cannot join.

**Family.** For a child an adult who looks after the profile must be in the call. The patient can invite a family member who has an account, with a code of six digits. A link alone lets nobody in.

**A bad network.** When it gets weak, the picture goes first and the sound stays. When it breaks, the page tries for 20 seconds by itself. If the doctor is gone, the time is held for 15 minutes and the doctor can call again. After every broken call the doctor answers: did the patient get enough? "No" leads to a new call or money back.

**Recording.** Every call is recorded from start to end, on our own server, with picture and sound of each person in files of their own. Nobody hears anybody before the recorder runs. Both are told at the start: "This call is recorded." The files are locked with a key; who steals the disk sees nothing.

**Consent by voice.** When a caregiver or a health worker booked and the patient could not tick, the doctor asks aloud. The patient says yes on the recording. If the patient says no, the recorded part is deleted, the call ends and all the money goes back.

**Watching again.** The patient can watch the recording for 7 days, on our page only, after entering the PIN. There is no download. The doctor of the consult can watch it as long as it exists. After 7 days the patient can ask for it; one member of staff approves, another delivers.

**Quality.** Every night the computer picks 5 of 100 consults. The medical lead watches them, gives points and writes a remark. Every view by staff needs a reason and leaves a line. Operations and supervisors get the sound only.

**What does not come here:** ringing when the browser is closed (that needs the phone app), the computer that listens and writes (WP-20), the prescription (WP-17).

## Requirements and layers

| Requirement | Where in this plan |
|---|---|
| FR-CALL-01, 02 video and sound calls | 16a, decisions 1 to 13 |
| FR-CALL-03, 04, DR-07 weak network, break, "enough service?" | 16a, decisions 14 to 17 |
| FR-CALL-05 ring | 16a on the open page and by SMS; with a closed app WP-30 |
| FR-CALL-06, 07 papers and chat | 16a, decision 19 |
| FR-CALL-08 invited people | 16a, decision 6 |
| FR-CALL-09, DR-08, DR-23, CR-10, BR-07 recording and who watches | 16b, decisions 21 to 38 |
| FR-CALL-10 numbers about quality | 16a, decision 20 |
| FR-CALL-11 checklist | 16a, decision 18 |
| FR-CALL-12 the sign "AI is listening" | 16a: shown only when `ai.indicator` is on. The words "This call is recorded" are always shown |
| FR-ACC-05, BR-06 children | decision 6 |
| FR-ACC-07, RL-16 consent before the call and by voice | decisions 7, 24 |
| FR-ADM-05 a recording after 7 days | 16b, decision 36 |
| NFR-04 in the call in under 5 seconds, sound at 32 kbps, back within 20 seconds | "Measured", "Proof" |

### Not in WP-16, and who builds it

| Not here | Who |
|---|---|
| The computer that listens, the written text, hints for the doctor | WP-20; it gets a door (Interfaces) |
| Notes, prescription, **closing** a consult | WP-17. WP-16 ends the call; the consult stays `ended` until WP-17 closes it |
| The doctor's full workspace around the call | WP-19; WP-16 builds a plain call page that WP-19 puts into its own |
| Money back in taka | WP-13. WP-16 writes what is owed, as WP-12 does |
| Complaints and incidents as a reason to watch | WP-15 and WP-24 bind `RecordingBasis`; until then that reason answers no |
| The health worker's side of an assisted consult | WP-24 (CR-12-11). The rule and the role are here, the way in is not |
| Ringing with a closed app, full-screen call, CallKit | WP-30 |
| Copies for safety, copies outside the country | WP-25 |

## What stands today (read in the code)

| Piece | Where | What it means for this plan |
|---|---|---|
| Module `Calls` | `app/Modules/Calls/`: 13 plain models and a README | no provider, Action or route; WP-12 adds `OpenConsult`, `MoveConsult`, `RecordingModeFor`, `ServesConsult` first |
| `consults` | `database/migrations/2026_12_13_000600` lines 40 to 110; `consults_guard` lines 113 to 146 | states only go forward; from `in_progress` there is no way to `cancelled`; a consent row is needed from `in_progress` on (`consults_consent_check`); the doctor cannot change once it runs; recording mode and AI answer are NOT NULL |
| Checklist | same file, lines 148 to 161 | three keys, one row each |
| `call_sessions`, `call_participants` | `2026_12_13_000610` lines 32 to 77 | one row per try, number unique per consult; one identity per session |
| `call_invites` | lines 79 to 100 | one open invitation per person and consult; the code as SHA-256 |
| `call_drops` | lines 102 to 124 | who, when, back when, held until, outcome; `outcome` may be empty |
| `call_quality_stats` | lines 126 to 152 | one row per person and minute, month tables |
| `call_messages` | lines 154 to 174 | append-only, text sealed, or a file |
| Recording rules, recordings, tracks | `2026_12_13_000620` lines 29 to 110 | one recording per consult, `retention_until` NOT NULL, one row per track with the id of the recorder's job |
| Who watched | lines 112 to 156 | append-only; staff reasons from 10 letters on; `quality_review`, `complaint`, `incident` need the case |
| `recording_replays` | lines 158 to 174 | made for HLS and per purpose; `recording_requests` points at it (`2026_12_14_001400` lines 45 to 88) |
| `quality_reviews` | `2026_12_14_001400` lines 90 to 112 | **`total_score` and `scores` are NOT NULL, so a review that is only handed out cannot be stored honestly** (migration 016020) |
| Permission keys | `database/data/permission-matrix.php` lines 392 to 477 (12 keys of M05), line 845 `admin.quality_review.run` | all there; the watching key gives operations and supervisors a star: sound only |
| Settings | `settings-catalogue.php`: default mode 488, replay days 496, ring 504, empty room 512, token 520, invite code 528, SMS 552, hold after a break 358, "not enough" 293, sign of AI 1253, share of reviews 1431, points 1439, years 1585 and 1593 | read for the first time |
| Two rules between settings | `Core/Settings/Checks/{ReplayBelowRecordingRetention,VideoRetentionWithinRecordings}.php` | stay |
| Call server | `infra/local/compose.yaml` line 90: **LiveKit 1.13.11**; `CallServerCheck` asks for its page only; `config/services.php` lines 31 to 35 | raised first (decision 1) |
| Recorder | none: no Egress container anywhere | NEW service |
| Notices from outside | no route takes one yet | the first; its signature check is in decision 9 |
| **How recordings are locked** | `app/Core/Files/Bucket.php` line 35: `Recordings` is `Encryption::Bucket`, "only the storage's own encryption" (`Encryption.php` lines 13, 14) | **our storage has none.** Shown in "Measured"; decision 27 |
| Playing in pieces | `FileStore::playLink()`, `play()`, `isPlayed()` (line 677: only buckets that are played, and never an envelope) | used, with one more kind of lock |
| `EnvelopeCipher` | readable only from the beginning | not usable for jumping in a film |
| `RecordConsent` | `Accounts/Actions/Consent/RecordConsent.php` lines 61 to 81, 124 | knows `doctor_verbal` and asks for the place in the recording |
| `AiListeningStatus`, `AiListeningChanged` | Accounts | asked again when the call starts |
| `DoctorConsentStatus` | `Doctors/Support/DoctorConsentStatus.php` line 15 | a doctor without the consent of the onboarding gets no token |
| `PinResetCooloff` | `Foundation/Support/PinResetCooloff.php` line 17 | 24 hours after a reset of the PIN no recording is shown |
| `LegalHolds` | `Accounts/Support/LegalHolds.php` line 17 | asked before anything is deleted |
| `ConsultAccessResolver` | `Core/Auth/Contracts`, bound to "no" | WP-12 binds it with the first bookings; WP-16 only adds the call itself |
| `person-data-map.php` | lines 120 to 124 | five open rows with owner WP-16 |
| Browser library | `package.json` has `laravel-echo`, `pusher-js`; no LiveKit | `livekit-client` is added |
| Page rules for camera | no `Permissions-Policy` header and no `connect-src` anywhere | decision 13 |

## Database first

### What is added (three migrations, sorted after WP-12; each `down()` complete and tried with rows in the tables)

**`016000_extend_call_tables.php` (16a)**

| Table | Column or rule | Why |
|---|---|---|
| `call_sessions` | `opened_by_role`; `gate_opened_at`, `gate_reason` (`recording`, `mode_off`, `without_recorder`) set together; `last_seen_at` (last time the call server answered about this room); `closed_at` (room deleted there) | the gate (8), "unknown" for no-shows (11), finding forgotten rooms |
| `call_sessions` | partial UNIQUE (`consult_id`) `WHERE ended_at IS NULL` | one open room per consult, held by the database |
| `call_sessions` | `end_reason` gets `consent_refused`, `time_limit` | two ends that exist |
| `call_participants` | partial UNIQUE (`call_session_id`, `user_id`) `WHERE user_id IS NOT NULL` | one person, one place |
| `call_participants` | `connected boolean NOT NULL DEFAULT false`, `seen_at`, `removed_at`, `removed_reason`, `video_seconds integer NOT NULL DEFAULT 0`, `device_session_id` | who is there now; who was taken out; seconds of picture (12); which device |
| NEW `call_rings` | `id`, `call_session_id` FK, `rung_by` FK users, `rung_at`, `sms_at`, `answered_at`, `declined_at`, `ended_at`; at most one of the last three "answers"; partial UNIQUE (`call_session_id`) `WHERE ended_at IS NULL` | the proof that the doctor called; one ring at a time; one SMS per ring |
| NEW `call_server_outages` | `started_at`, `ended_at`; partial UNIQUE on a constant `WHERE ended_at IS NULL` | "unknown" instead of a no-show (11) |
| `call_drops` | CHECK: an outcome other than `reconnected` needs `decided_by` (NEW, FK users) or `decided_by_system = true`; partial UNIQUE (`call_session_id`, `party`) `WHERE reconnected_at IS NULL AND outcome IS NULL` | who answered "enough?"; one open break per side |
| `call_invites` | `wrong_tries smallint NOT NULL DEFAULT 0`, `terms_version`, CHECK `accepted_at IS NULL OR terms_version IS NOT NULL` | six digits need a limit; the terms were ticked |
| `consults` | `RowVersion` is not used here: the call moves too often. `service_outcome` needs `service_outcome_note` when it is `not_enough` (CHECK) | "no" needs a sentence (DA-21); when the system decides, it writes a fixed one |
| `bookings` | refund words of plan-WP-12 decision 29 plus `call_not_enough`, `consent_refused` | both exist in `refunds_reason_code_check` already (`2026_12_13_000910` line 252) |

**`016010_extend_recording_tables.php` (16b)**

| Table | Column or rule | Why |
|---|---|---|
| `recordings` | `gap_ms bigint NOT NULL DEFAULT 0`, `keep_from_ms` (only for "consent by voice, mode off") | "partial" says how much is missing |
| `recordings` | status `not_recorded`; CHECK it has no tracks and carries `not_recorded_reason` | decision 26: a call without the recorder leaves a row, not silence |
| `recording_tracks` | `started_at`, `ended_at`, `offset_ms` (place in the call), `sha256 bytea` 32 bytes, `sealed_at`, `clear_deleted_at`, `intake_key`; `piece_no`; `status` gets `asked`, `sealing`, `deleted`; `egress_id` may be NULL while `asked` | from the recorder to the locked file, each step visible |
| `recording_tracks` | partial index (`created_at`) `WHERE clear_deleted_at IS NULL` | nothing in clear is forgotten |
| `recording_replays` | `purpose` and `hls_prefix` go; `kind` (`full`, `sound`); partial UNIQUE (`recording_id`, `kind`) `WHERE status IN ('queued','composing','ready')` | one copy serves everybody who may watch. **Who** watched and **why** stands in the log, where it belongs |
| NEW `recording_replay_files` | `replay_id` FK CASCADE, `call_participant_id` FK, `file_id` FK RESTRICT, `offset_ms`, `duration_ms`; UNIQUE (`replay_id`, `call_participant_id`) | one film per person |
| `files` | `encryption` gets `pieces` | decision 28 |
| `buckets` | config key `intake` for the recorder's clear files, no `files` rows in it | decision 27 |

**`016020_extend_quality_reviews.php` (16b):** `total_score` and `scores` may be empty while `assigned` and must be there when `done`; `criteria` (the list of questions as it was when the review was handed out); `assigned_at`; the reviewer cannot be the doctor of the consult (guard).

### Every real query and its index

| Query | Index |
|---|---|
| Rooms to look at every 15 seconds: `call_sessions WHERE ended_at IS NULL` | the partial UNIQUE of 016000 |
| Rooms ended by us, but not yet deleted at the call server | `call_sessions_unclosed_index (ended_at) WHERE ended_at IS NOT NULL AND closed_at IS NULL` |
| Who is in this room | `call_participants_session_identity_unique` |
| Is this person in a call now (second consult at the same time) | `call_participants_user_id_index` |
| Breaks whose hold has run out | NEW `call_drops_hold_index (hold_until) WHERE outcome IS NULL AND reconnected_at IS NULL` |
| Rings to end or to send as SMS | the partial UNIQUE of `call_rings` |
| Chat of a consult | `call_messages_consult_sent_index` |
| Numbers of a consult | `call_quality_stats_consult_minute_index` |
| Tracks to seal or to clean | the partial index of 016010 |
| "My recordings", 20 at a time | `consults_person_started_index`, then `recordings_consult_id_unique` |
| Recordings whose time is over; pictures whose time is over | `recordings_retention_index`; NEW `recordings_video_retention_index (video_retention_until) WHERE deleted_at IS NULL AND video_retention_until IS NOT NULL` |
| Copies to clear away | `recording_replays_expiry_index` |
| Who watched this recording | `recording_access_logs_recording_started_index` |
| Open requests | `recording_requests_status_created_index` |
| Reviews of a reviewer | `quality_reviews_reviewer_status_index` |
| Consults of yesterday for the sample | NEW `consults_ended_index (ended_at) WHERE ended_at IS NOT NULL` |

Each one gets a line in `IndexUseTest`, with 100,000 rows.

### What breaks as we grow

| | Today, 100 consults a day | 1,000 a day | 10,000 a day |
|---|---|---|---|
| Calls at the same moment (15 minutes, 10 hours a day, peak three times the middle) | about 8 | about 75 | about 750 |
| Call server | about 1 processor | about 10; one server is enough (LiveKit's own test: 16 processors carry 150 people who all see each other at 85 percent) | several servers with one Valkey |
| Recorder | 32 recordings, about 3 processors and 1 to 3 GB | 300 recordings, about 22 processors: **three machines of their own** | about 30 machines |
| Files | 21 GB a day | ten times | a storage of its own |
| Database | 20 rows a minute of numbers | 150 | 1,500; month tables carry it |
| The look every 15 seconds | one job per room | the same job for 20 rooms at once | on a worker of its own |

Counted from "Measured", where three calls with twelve recordings took about 1.2 processors together.

**What breaks first is the disk, then the recorder.** The health page shows both before that (decision 25, 39).

## Decisions

### Rooms, people, tokens (16a)

1. **LiveKit is raised to 1.14.1 before anything else.** We run 1.13.11 (`infra/local/compose.yaml` line 90; the running container says `"version": "1.13.11"` in its start line). LiveKit 1.14.0 of 10 Dec 2026 "fixes security issues" and says: "We recommend that deployments on v1.13.11 or earlier upgrade" (github.com/livekit/livekit, release v1.14.0, read 24 Dec 2026). Its change 5335 names two that hit us directly: "Clients could choose their own identity", and "A publisher could crash the server process with one crafted packet or message ... every room on the node was dropped". 1.14.1 is of 16 Dec 2026. The upgrade is one line, its own small commit, and must not wait for this package: see "Change requests".
2. **A room is one try to call, not one consult.** Its name comes from `call_sessions.id`. spec/03 section 11 and spec/05 section 4 name the room after the consult. Reason: a self-hosted LiveKit does not take a token back when a person is removed (docs.livekit.io, "Tokens and grants"). A new room for every call-back makes all older tokens worthless. `room.auto_create` is off, so a token cannot open a deleted room again.
3. **LiveKit learns no names.** The identity in a room is the id of the `call_participants` row; no name, no metadata. The names come from our own server. So neither the logs of LiveKit nor the paths of the recorder hold a person's name.
4. **One person, one place in a room.** The same person gets the same identity again. A second device pushes the first one out: measured, the first gets `DUPLICATE_IDENTITY` at once. The page says "You moved this call to another device" and does not come back by itself (else the two devices push each other out for ever). The page asks before it takes over. spec/05 wants person plus device; two devices of one person would whistle, and one could listen unseen.
5. **What a token allows.** Every right is named, because LiveKit grants what is left out: this one room, `canPublish` with camera and microphone only (an audio consult: microphone only), `canPublishData` false, `canUpdateOwnMetadata` false, `canSubscribe` false until the gate is open (8). It is signed by a small class of our own (HS256, `Support/CallToken`); there is no official PHP library, and the community one (agence104, 1.3.5) brings more than we need. Life: `calls.token_minutes` (10). That limits the first entry only; LiveKit renews the token of whoever is connected. So a person who is taken out is removed there, marked in our table, and thrown out again if they come back with the old token.
6. **Who may enter,** asked by our server at every token, in one class (`Support/MayEnter`):

| Person | Condition | Role |
|---|---|---|
| Patient | the consult is theirs | `patient` |
| Family adult | manages the dependant's profile (`PersonAccess`) | `guardian` |
| Caregiver | the scope `consults`, link alive | `caregiver` |
| Health worker | an open assist session for this person (WP-24 opens the way in) | `health_worker` |
| Invited person | has an account, took the code, ticked the call terms | `invitee`, or `family_adult` when they are one |
| Doctor of the consult | approved, in date, login active, consent of the onboarding: **the same rule as `ListedDoctors`, `DoctorsOnDuty` and `DoctorConsentStatus`, asked and not written again** | `doctor` |
| Everybody else, supervisors too | never | none |

   - **A child** (under `accounts.own_account_age`): the gate does not open before a managing adult is in the room, and a caregiver or an invited person gets no token before that. When the adult leaves, the doctor sees "no adult in the call" in red; the call is not cut, the doctor decides.
   - At most `calls.max_people` (6) in a room. Every person in it is shown with name and role, on every side. Hidden places exist for the recorder and, later, WP-20 only.
   - Asked again: at every token, and whenever a link, a login or a right changes (listeners on the events of WP-08 and WP-11). Whoever lost the right is removed within one look (10).
   - An invitation: six digits, `calls.invite_code.expiry_minutes` (30), stored as SHA-256 with the id of the invitation, five wrong tries and it is dead, the same answer for "wrong" and "unknown". It is sent to the account with exactly this phone number; the page never says whether that number has an account (as WP-08 does it).
7. **Consent before the door.** With a consent row: token. Without one: only when a caregiver, a health worker or an acting adult booked, then the call waits for the voice (24). Every other case: 422 `consent_required`, with the tick on the same page.
8. **Nobody hears anybody before we say so: the gate.** Everybody enters with `canSubscribe` false. `OpenGate` runs when: the doctor and the patient's side are in, the child rule holds, consent is there, and **the recorder has written "started" for every sound track** (or the mode is `off`). Then one call per person to LiveKit opens hearing and seeing, the consult goes to `in_progress`, the booking to `in_call`, `started_at` is set. This is how "start to end" (FR-CALL-09) is kept. Measured: after the opening the sound arrives after 0.06 seconds and the picture after 0.14, by themselves, without a new connection.
   - Whoever comes later (invited, camera switched on, second device) is heard at once; their recorder starts about half a second after them. That gap is written down (`gap_ms`).
   - In 16a, before the recorder exists, the gate opens with the reason `mode_off`, on practice machines only.

### What the server believes (16a)

9. **A notice from LiveKit is a doorbell, not a fact.** The route `POST /webhooks/livekit` checks the signature (JWT of our key, and the SHA-256 of the body as it came), refuses a token older than 5 minutes, writes nothing, starts one job for this room, and answers 200. The job **asks LiveKit** who is there and which recordings run, and writes that under a lock on the `call_sessions` row. So a notice that comes twice, late, in the wrong order or never changes nothing. LiveKit's own page promises no delivery. Measured: a notice answered with 500 comes again with the same id after 1, 2, 4 and 8 seconds, and all later ones wait behind it. After the fifth try a notice is given up for good (measured with an outage of 150 seconds), and the ones behind it come late.
10. **It also asks by itself:** `LookAtRoomsJob` every 15 seconds for each open room. The exact time of joining and leaving is taken from the notice when it fits what the look saw. The look is the truth, the notice is the speed.
11. **`CallPresence` for WP-12** answers from this table: doctor there, patient's side there, both, nobody. "There" means in the room. The page opens the room 10 minutes before the start and the patient waits inside it, without sending a picture. **"Was there" means: seen by at least one look at or after the start of the consult.** Who came early and left before the start was not there; who left during the grace time was. The answer carries the first and the last time, and the office sees them. **The answer is `unknown`** when the last good look is older than 60 seconds, or when the call server did not answer at any moment between the start of the consult and the end of the grace time (NEW small table row per outage: `call_server_outages`: `started_at`, `ended_at`, at most one open; migration 016000, written by the same job). Then nobody pays for a no-show. A patient who pressed "Join" and could not get in (no microphone, network) is written as "tried" and shown to the office next to the no-show.
12. **Seconds of picture** (spec RT-32, WP-17 needs them for some medicines) are counted from what the server sees every 15 seconds: the doctor's and the patient's picture are both sent and not switched off. Numbers a browser sends are never used for it. They land in `consults.video_seconds` at the end.

### The page (16a)

13. **Which browsers.** Android Chrome, iPhone Safari (the newest three main versions), desktop Chrome, Edge, Firefox. Inside Facebook, Messenger or Instagram the camera may not work (step 0 looks): the page recognises them and shows "Open in Chrome" or "Open in Safari" with a copy button. The headers: `Permissions-Policy: camera=(self), microphone=(self)` and `connect-src` for the call server on the call pages only; everywhere else both are switched off.
    - The sound of the others may start only in a tap (LiveKit's README, and stricter on the iPhone): the button "Join" is that tap.
    - The screen stays awake while the call runs (`WakeLock`, where the browser has it).
    - Our own picture is switched off by the phone when the page goes to the background. The other side reads "camera paused".
14. **How the picture is sent.** H.264, one size, at most `calls.video_lines` (540) and `calls.video_kbps` (900), 24 pictures a second, **"keep the size, drop pictures"** (`maintain-resolution`), no second small version (`simulcast: false`). Reason: the recorder writes the picture as it comes; when its size changes in the middle, old players stop. A small version would help only a third person on a bad line. Sound: Opus with 32 kbps (NFR-04), with the doubled packets LiveKit switches on by default against losses.
    - A phone that is turned round changes the size after all. How the recording and the player take that must be seen on real phones ("What only two real phones can show").
15. **Weak network.** The page watches LiveKit's quality word and its own numbers. "Poor" for 8 seconds: our own picture goes off; still poor after 8 more: the other's picture too. The sound stays. A bar says "Weak network, sound only". "Good" for 20 seconds: the page offers the picture, it does not switch it on by itself.
16. **A break.** The page tries for `calls.reconnect_seconds` (20) by itself; the library's own pauses fit (0, 0.3, 1.2, 2.7, 4.8 seconds, then 7). A row in `call_drops` is written when our look finds the person gone, not by the browser.
    - Patient gone: the doctor sees "The patient is gone", with "Call again" and "End".
    - Doctor gone: the patient sees "The connection to the doctor broke. We hold your time until 18:45" (`booking.doctor_drop_hold_minutes`, 15).
    - The consult is `interrupted` from the 20th second on, and `in_progress` again when both are back.
    - A call-back opens a new room (2) and rings (17). After three calls without an answer the page tells the doctor to end.
17. **"Did the patient get enough?"** After every break that ended the call, the doctor must answer before anything else on that page. Yes: the consult goes to `ended`. No, with one sentence: "call again" as long as the time is held, or money back: `refund_bp` from `refunds.not_enough_service_bp`, reason `call_not_enough`, in the same transaction.
    - **The doctor does not come back and does not answer:** at the end of the held time the system decides for the patient: `not_enough`, everything by that setting, `decided_by_system`, a line for the office. The doctor can still write the sentence.
    - A normal end by the doctor asks nothing.
18. **The end.** The doctor can always end the call, whatever is still open (RT-24). The patient's side leaves; when nobody of it is left for 20 seconds it is a break, not an end. After `calls.max_minutes` (120) the system ends the room, with a word 5 minutes before. An empty room closes after `calls.room_empty_seconds` (300). **At the end our server deletes the room and looks again** that it is gone; a room it could not delete is tried every 15 seconds and is red on the health page.
    - Then: consult `ended`, booking `completed`, `FinishPatient` for an instant consult, `video_seconds` and `quality_summary` written, the event `ConsultCallEnded`.
    - The three points of the checklist are ticked during the call or after it. The third exists only for a child. WP-17 asks for them when it closes.
19. **Chat and papers.** A line goes to our server, is stored sealed, and is then announced on the channel with its id only. Never through LiveKit's data channel, so it is saved, can be exported, and is not lost in a break. A paper goes through `FileStore` (type, size, picture made smaller) into the vault of the patient, marked with the consult; what the patient hid stays hidden. The doctor sends papers the same way. Both work 30 minutes before the call and until the consult is closed.
20. **Numbers about quality.** The page sends one row per minute (kbps, lost packets, delay, quality word); at most 3 minutes back, only for the own place. They serve the office and us, never a decision about money. `quality_summary`: middle, worst minute, breaks, seconds with sound only.

### Recording (16b)

21. **Each track is recorded for itself, without cutting it anew** (Egress `StartEgress`, preset `PASSTHROUGH`; Opus without cutting anew since 1.16.0). Sound as `.ogg`, picture as `.mp4`. Automatic room recording is not used: it cannot wait for a consent and cannot leave out the picture.
22. **Our server starts every recording itself,** as soon as a track appears and consent is there; first the row `asked`, then the call to Egress, then its id. When the answer is lost, the look (10) finds the running recording by its path, which holds the id of our row. So none is forgotten, and one that runs twice is stopped.
23. **In pieces of `recordings.piece_minutes` (5).** Egress writes a recording to its own disk and sends it only at the end. **When it was killed in our test, nothing at all was left.** So our server starts a new recording of the same track every 5 minutes and stops the old one when the new one runs (tried with 5 seconds of overlap; the pictures follow each other without a hole in their times). At most 5 minutes can be lost, files in clear are small and are locked soon, and no single job gets big. The smaller pieces that Egress could make itself (HLS) are refused for `PASSTHROUGH`.
    - `recording_tracks` holds one row per piece: `piece_no`, UNIQUE (`call_participant_id`, `kind`, `piece_no`).
    - The join throws the overlap away. Where a piece begins is counted from its end: end minus the length of the file. Egress says when it started, but a picture begins with the next key picture (in our test 1.4 seconds later; a browser is asked for one and sends it at once).
    - **Is the recorder alive?** `ListEgress` cannot be believed: a dead one stayed `ACTIVE`. What counts is whether its place is in the room (`ListParticipants`, measured: gone 20 seconds after the death). Then new recordings are started at once and the hole is written down.
    - A release never stops the recorder hard: asked to stop, it finishes its running recordings first (measured). The new one is started before the old one goes.
24. **Consent by voice** (RL-16 d, FL-09 5b to 5d). The gate opens for the talk, the consult stays `waiting`, nothing is recorded, the AI is off. The doctor presses "Patient agreed": the recorder starts, a clock of `calls.spoken_consent_seconds` (120) runs. The doctor asks once more on the recording and presses "Confirmed": `RecordConsent` writes `doctor_verbal` with the place in the recording, counted from the recorder's own start time; then `in_progress`.
    - No, or the clock runs out: the recorder stops, the files are deleted (also the clear ones, and the job looks that they are gone), the call ends with `consent_refused`, consult `cancelled`, booking `cancelled` with everything owed back. The database has no way from `in_progress` to `cancelled`, which is why the consult waits.
    - In the mode `off` the database still wants the place in the recording. So only the sound of the consent is recorded and kept (`keep_from_ms`), and the recorder stops at "Confirmed".
25. **The recorder before the call.** Before the doctor's "Start" the server asks: does the recorder answer, is there room for this call, is the free room of the store above its floor (`FreeRoom` of WP-23). Each recorder says itself when it is full (by processor and memory).
26. **The recorder fails.** What the two see and what happens is Question 2. Technically both ways exist: `gate_reason = 'without_recorder'` and a row `not_recorded` with the reason, or a wait. In the middle of a call: it is tried again at once and then every 15 seconds; the missing time goes to `gap_ms` and the recording becomes `partial`; the office gets a line, never silence.

### Where the recordings lie (16b)

27. **The storage does not lock our recordings. We do it ourselves.** Garage answers "Unimplemented action" (501) to both `GetBucketEncryption` and `PutBucketEncryption`; it even takes a file **with** the request to lock it (`x-amz-server-side-encryption: AES256`), says 200 and locks nothing ("Measured"). Egress cannot send a key of its own with a file. So today's comment in `Bucket.php` (lines 26 to 29) describes a protection that does not exist.
    - The recorder gets its own key that can **only write**, into a new bucket `intake`. Measured: that is enough for it. A stolen recorder key reads nothing.
    - `SealTrackJob` (queue `media`) takes each finished track, counts its SHA-256, checks the kind and the length against what Egress said, seals it (28), stores it in `recordings`, reads it back once, then deletes the clear file. Then the row says `complete`.
    - A clear file older than 15 minutes is red on the health page. When the store does not answer, Egress writes to its own folder (`backup`, measured: after 8 seconds, and it says so in the notice); that folder lies on a volume, and a job brings the files in.
    - The disk of the server is encrypted as a whole as well: a clear file lies there for minutes. That belongs to the deploy (WP-25).
    - **Not only recordings:** `ClinicalDocs`, `Staging`, `ReplayCache`, `Backups` and `HealthVideos` stand in the same line 35. WP-16 changes `Recordings` and `ReplayCache` and the comment. The others are a point for the lead ("Change requests").
28. **Sealed in pieces.** NEW `Core\Files\PieceCipher`, `Encryption::Pieces`: every MB is sealed for itself (XChaCha20-Poly1305, random nonce) and bound to the file's id, its number and the count of all, so no piece can be exchanged, moved or left out. The key of the file is wrapped by the app key, as with an envelope. Playing opens only the pieces it needs, through the same `playLink` and `play` as health videos; `isStreamOnly()` takes in `ReplayCache`. HLS is not used (plan-WP-10 decision 24a).
29. **How long.** `retention_until` = end of the call plus `retention.recordings.years` (5); `video_retention_until` plus `retention.recordings_video.years`: Question 1. `DeleteOldRecordingsJob`, every night: asks `LegalHolds`, an open complaint, incident or request first; deletes the files, keeps the rows (that there was a recording, who watched). The picture can go earlier than the sound.

### Watching (16b)

30. **For watching, one film per person is put together:** picture unchanged, sound as AAC (to our knowledge older iPhones do not play Opus in OGG; step 0 looks). The two films stand side by side with one play button; the sound of the doctor is the clock, the other follows. Measured: a film of 43 seconds out of two pieces, sound made new, was ready in 1.1 seconds with two processors; it played to the end without an error. 15 minutes are therefore about half a minute, counted and not tried.
31. **It is made when somebody asks,** not for every call, because few are ever watched. The page says "We prepare your recording". The copy is sealed like the original, serves everybody who may watch, and is deleted `recordings.copy_hours` (24) after it was last played. The tracks stay the truth.
32. **The kitchen for it is the locked container of plan-WP-23** (decisions 5 to 7 there), because a stranger's browser made these pictures. An own instance with own folders, so a long health video never holds up a patient. **Whichever of the two packages is built first makes the image, the script and the class that talks to it; the other uses them.** WP-16 comes first if the order of build-readiness stays.
33. **Who may watch** is one class, `Support/MayWatch`; its answer is one of five words of basis or no. It is asked at the page, at the address, and for every MB:

| Who | When | What | Reason |
|---|---|---|---|
| Patient; managing adults of a dependant; the grown child alone after the move to an own account | until `patient_replay_until` | picture and sound | none; PIN again (`step-up`), not within 24 hours after a PIN reset |
| Caregiver | only with the scope `recordings`, which exists only while `caregiver.may_share_recordings` is on (today off) | as the patient | none |
| Doctor of the consult | as long as it exists | picture and sound | none; two-step again |
| Medical lead, admin | the consult is in a quality sample handed to them, or a complaint, an incident (`RecordingBasis`) | picture and sound | 10 letters or more |
| Operations | a complaint, or delivering a request | sound only | the same |
| Supervisor | an incident in the own shift | sound only | the same |
| Everybody else | never | 404 | |

    - "Sound only" is another file, not a hidden picture: the copy of kind `sound` never held one.
    - Nobody watches their own case as staff (`NotSelf`).
34. **A stream, no download.** 1 MB at a time, `no-store`, only from our own page, the address dies with the session. For staff the page writes the viewer's name and the time across the picture. **Said plainly:** nobody can stop a person from filming the screen.
35. **Every view leaves a line** before the first MB: who, role, why, which case, from when; the end is written when the page closes or after 5 minutes of silence. The patient sees in "Who opened my record" that staff watched, with the role and the kind of reason.
36. **After 7 days: a request** (FR-ADM-05). The patient writes why. Medical lead or admin approves (never the person who asked), operations deliver: the patient gets a new window of `recordings.request_days` (3) on the same page. The spec's second way, "secure copy", is not built: a file that leaves us cannot be taken back. Closed by itself at the end of the window.
37. **Recording rules** (CR-10). Page for admin and medical lead: by speciality, by kind of consult, or both; mode; a reason; who and when. No row = picture and sound. It counts for consults that are opened afterwards; `RecordingModeFor` asks again when the call starts, and the stricter of the two counts.

### Quality review (16b)

38. **The sample.** Every night, from the consults that ended the day before with a recording: `quality.sample_bp` (500 = 5 of 100), at least one when there was any, drawn by the server's random numbers, evenly over the doctors. Handed out in turn to active medical leads, never to the doctor of the consult. If there is no medical lead, the sample waits and the page says so.
    - The page: the film, the list `quality.review_criteria` with "no, partly, yes" each, a remark (sealed). Points = share of what could be reached, 0 to 100. The list is stored with the review.
    - The doctor sees the own points and remarks, without the name of the reviewer. Nothing happens to a doctor by itself.
39. **Sizes are watched.** The health page shows: free room, clear files, tracks that did not end, recorder full, gaps per 100 calls.

### Network (16a prepares, the deploy opens)

40. **Way in, in this order:** UDP on one port (7882), then TCP (7881), then TURN with TLS on 5349, TURN/UDP on 3478 (docs.livekit.io, "Ports and firewall"). Mobile networks often put many people behind one address. Which way works in Bangladesh nobody has measured yet: list for two phones, point 1. LiveKit's own TURN is used, no second program. It needs an own name (`turn.`) and a certificate. Some office networks let only port 443 through: that needs a second address, because the website has 443. Not now; CR-16-06.
41. **The page's address and ours differ.** Phones go to `wss://calls.<our name>`, PHP to `http://livekit:7880` inside. Two settings of the environment, `LIVEKIT_PUBLIC_URL` and `LIVEKIT_URL`.
42. **New settings:** `calls.enabled` (yes; the door of "Rollback"), `calls.open_before_minutes` 10 (0 to 60), `calls.max_people` 6 (2 to 10), `calls.video_lines` 540 (360 or 540 or 720), `calls.video_kbps` 900 (300 to 2500), `calls.reconnect_seconds` 20 (10 to 60), `calls.spoken_consent_seconds` 120 (60 to 300), `calls.max_minutes` 120 (30 to 240), `recordings.copy_hours` 24 (1 to 168), `recordings.request_days` 3 (1 to 14), `recordings.piece_minutes` 5 (2 to 15), `recordings.wait_seconds` 30 (10 to 120, Question 2). The words, the 15 seconds of the look and the 60 seconds of "unknown" are fixed in code: no-shows depend on them.

## States

**The try to call** (`call_sessions`, moved only under a lock on its row):

| From | To | Who moves it | What follows |
|---|---|---|---|
| none | open | the first person who asks for a token, not earlier than 10 minutes before; a call-back; a duty doctor's "yes" | room at LiveKit |
| open | gate open | `OpenGate` (8), or "Patient agreed" (24, without the consult moving) | hearing on |
| open, gate open | ended `normal` | the doctor ends | consult `ended` |
| the same | ended `patient_dropped`, `doctor_dropped`, `network` | the look: gone for longer than `calls.reconnect_seconds` | `call_drops`, consult `interrupted` |
| the same | ended `consent_refused` | "refused", or the clock of 24 | recording deleted, consult and booking `cancelled`, all owed back |
| the same | ended `timeout`, `time_limit` | empty for 5 minutes; 120 minutes over | as a break; as a normal end |
| the same | ended `service_down` | the call server knows the room no more (restart, crash) | a new room is offered to both at once, no answer "enough?" is asked, nobody is at fault |
| ended | closed | the look has seen that the room is gone there | none |

**The consult** (guard of WP-04): `waiting` > `in_progress` at the gate or at "Confirmed"; `in_progress` <> `interrupted` at a break and back; `ended` at the end; `closed` by WP-17. **The booking:** `in_call` with `in_progress`, `completed` with `ended`.

**A recording:** `recording` > `processing` (call over) > `ready`, or `partial` (something is missing, `gap_ms` says how much), or `failed` (nothing usable); `not_recorded` from the start; `deleted` at the end of its time. A late track makes `partial` into `ready` only when the gap is closed.

**A track:** `asked` > `active` > `sealing` > `complete`; `failed` from every one of the first three; `deleted`.

**A copy for watching:** `queued` > `composing` > `ready` > `expired`, or `failed` (one more try, then a line for the office).

**A request:** `requested` > `approved` > `delivered` > `closed`, or `rejected`. **A review:** `assigned` > `done`, never changed afterwards.

## Lock order

The order of plan-WP-12 ("Lock order", 1 to 9) stays: persons, users, slot, seat, booking, entry, consult. WP-16 adds behind the consult: **the open call session, its participants by id, the recording, its tracks by id, then new rows.** A job that starts at a session reads the consult's id first without a lock, locks from the front, and reads again.

LiveKit and Egress are **never** called inside a transaction: write what we want (`asked`), commit, call, write the answer. What gets lost between them, the look finds.

| # | Race, on two connections, both orders | What must be true |
|---|---|---|
| C1 | both sides ask for the first token at once | one session, one room |
| C2 | the look against a notice | one row per person, one break |
| C3 | the doctor ends against the patient comes back | ended, and the patient gets no new token |
| C4 | gate against a caregiver whose link ends | removed, or never let in |
| C5 | "Confirmed" against the clock of 120 seconds | one end; never a consent row on a cancelled consult |
| C6 | no-show job against the gate | `in_call`, or a no-show; never both |
| C7 | two jobs seal the same track | one file |
| C8 | delete at the end of the time against a request or a legal hold | the hold wins, or the file was gone before the hold |
| C9 | held time runs out against the doctor's "yes, enough" | one answer |
| C10 | the same person on two devices at once | one place |

## Threat model

| Danger | What could happen | What stops it | What is left |
|---|---|---|---|
| **A stranger in the room** (token passed on, guessed room, old token) | hears a consult | room names are random and new per try; the token names one place that belongs to one login; a second user of it pushes the first out and both see it; the gate; everybody is shown (2 to 6) | whoever has the unlocked phone of the patient. The doctor asks for age and identity (checklist) |
| **Listening in from inside** (supervisor, admin, somebody with the LiveKit key) | silent monitoring | no role gets a token; hidden places only for the recorder, whose identity must be one of our recordings: the look removes every other hidden one and raises an alarm | whoever holds the key of the call server could enter hidden for up to 15 seconds. The key lies with PHP and Egress only |
| **A faked notice** | a call ends, a no-show is written | signature and body hash; and even a true one only starts a question to LiveKit (9) | none known |
| **A client that lies** (other name, camera called microphone, numbers) | false data | rights in the token; 1.14 checks the kind of a track; names from our server; numbers serve nothing that costs money | none known |
| **The call server is stopped by one packet** | all calls end | 1.14.1; `restart`; `service_down` leads to a new room within seconds | the next hole of this kind; updates belong to the monthly routine (WP-25) |
| **Recordings are stolen** (disk, backup, bucket key) | the worst that can happen in this product | sealed by us, keys wrapped by the app key, which is not in the store; the recorder's key only writes; clear files live for minutes on an encrypted disk | whoever has the server and the app key together |
| **Staff watch out of curiosity** | trust is gone | a case is needed, a reason, a line before the first MB, sound only for operations, name across the picture, the patient sees it, a monthly list for the medical lead | a person with a real case who watches more than needed |
| **A stolen phone of the patient** | recordings of the last 7 days | PIN again, not within 24 hours of a PIN reset, new devices ask for the PIN | PIN and phone together |
| **A film as a weapon** (a changed browser sends broken H.264) | the program that joins films is taken over | the locked container of WP-23: no network, no secret, own user, one film at a time | as written in plan-WP-23 |
| **The address of a film is passed on** | somebody else watches | signed for this file, asked again for every MB with the login of the page | none known |
| **The recorder is a new program that everybody feeds** | it is taken over by a broken picture | own container without rights; its key only writes; it sees neither database nor app key; monthly update | it could record wrongly or send other bytes; the seal would lock them all the same |
| **Many rooms, many tokens** | the call server is full | one room per consult and only near its time; limiter `call_token`; at most 6 people | a patient can come and go; harmless |
| **Codes of invitations are tried out** | a stranger in the call | five tries, tied to one account, 30 minutes, limiter | none known |
| **Names in logs** | who saw which doctor | ids only at LiveKit and Egress; a test reads their logs | IP addresses in LiveKit's log, kept 7 days |
| **The patient does not know about the recording** | consent is worth nothing | tick with its text before booking, words on the page before "Join", words at the start for everybody, a fixed line in the call | whether the text is enough in law: the lawyer |

## Routes: who may call each one (deny by default)

Patient pages carry `auth`, `device-session`, `surface:app`, `idle`, `consent-current`, `person:consults`; P = `/app/people/{person}/consults/{consult}`. Console: `auth`, `device-session`, `surface:console`, `idle`. A stranger's id is 404 everywhere. NEW limiters: `call_token` (12 a minute per person), `call_write` (60 a minute), `call_numbers` (10 a minute), `call_code` (10 an hour per login and per address), `webhook_calls` (600 a minute per address; over it 429, LiveKit comes again).

**16a, patient's side**

| Route | Key and rule | Limiter | Writes and answers |
|---|---|---|---|
| GET P`/call` | `calls.join_token.get`, `MayEnter` | `api` | the page before and during the call; `no-store` |
| POST P`/call/token` | the same | `call_token` | session if none is open, participant; `{url, token, place}`; 409 `too_early`, `call_over`, `other_device` (goes on with `take_over: true`), `room_full`; 422 `consent_required`, `adult_missing`; 503 `call_service_unavailable`, the time stays held |
| GET P`/call/state` | the same | `api` | state, people, ring, held until; the page asks every 10 seconds, the channel is the fast way |
| POST P`/call/tried` | the same | `call_write` | "wanted to join and could not", with a word from a list |
| POST P`/call/ring/answer`, `/decline` | patient's side | `call_write` | `call_rings` |
| POST P`/call/leave` | the actor in the call | `call_write` | removed there |
| POST, DELETE P`/call/invitations` | `calls.call.invite`; person or manager | `call_write` | invitation, audit |
| GET, POST `/app/calls/code` | signed in; code, tick of the call terms | `call_code` | `invitee_call` consent, participant |
| GET, POST P`/call/messages`; POST P`/call/papers`; GET `/app/calls/papers/{file}` (signed) | `calls.chat.use`, a person of this call | `call_write`; `upload`; `api` | line, vault item; access log |
| POST P`/call/numbers` | a person of this call | `call_numbers` | minute rows |

**16a, doctor and office**

| Route | Key and rule | Limiter | Writes and answers |
|---|---|---|---|
| GET `/console/consults/{consult}/call`, POST `.../token`, GET `.../state`, `messages`, `papers`, `numbers`, `leave` | as above, the doctor of this consult | as above | access log `consult` at the page |
| POST `.../start` | `MayEnter` as doctor; name shown to the patient for 5 seconds or more (WP-12 decision 39) | `call_write` | session, ring; 409 `consent_due`, `recorder_not_ready` (16b) |
| POST `.../ring` | the same; one ring at a time | `call_write` | ring, notice, SMS after 30 seconds |
| POST `.../end` | `calls.call.end`; always allowed | `call_write` | the end (18), audit |
| PUT `.../checklist` | `calls.checklist.fill` | `call_write` | one point |
| POST `.../enough` | the same; after a break only | `call_write`, `Idempotency` | outcome, consult, what is owed; 409 `already_decided` |
| POST `.../call-again` | the same; as long as the time is held | `call_write` | new session, ring |
| GET `/admin/consults`, GET `/admin/consults/{consult}/call` | `calls.quality.read`; supervisor only the own shift | `api` | states, breaks, numbers, "tried"; no name of an illness |
| POST `/webhooks/livekit` | signature (9); no session, no CSRF | `webhook_calls` | one job |

**16b**

| Route | Key and rule | Limiter | Writes and answers |
|---|---|---|---|
| POST `/console/consults/{consult}/call/spoken-consent` | `calls.spoken_consent.record`; step `agreed`, `confirmed`, `refused` | `call_write`, `Idempotency` | decision 24 |
| GET `/app/people/{person}/recordings`; GET, POST P`/recording` | `calls.recordings.watch`, `MayWatch`, `step-up`, PIN-reset pause | `api`; `video_play` | state of the copy; a copy, two addresses, the line in the log |
| GET `/console/consults/{consult}/recording`, POST | the same, doctor | the same | the same |
| GET `/{app,console,admin}/media/recordings/{file}` (signed) | signature, login, `MayWatch` for every MB | `video_play` | the end of the view |
| POST `/admin/recordings/{recording}/open` | the same; reason and case; `step-up` | `api` | log line, copy (sound only by role); 422 `case_unknown` |
| POST P`/recording/request` | `calls.recording_requests.create`; after the 7 days | `call_write` | request; 409 `request_open` |
| GET `/admin/recording-requests`; POST `.../{request}/decide`, `/deliver` | `.approve` (not the own request); `.deliver` | `api`, `Idempotency` | audit, notice |
| GET, POST, DELETE `/admin/recording-rules` | `calls.recording_mode.change`, `step-up` | `api` | a rule is ended, never overwritten; audit |
| GET `/admin/quality-reviews`, GET, POST `.../{review}` | `admin.quality_review.run`, own reviews | `api` | points, remark; 409 `already_done` |

**API `/api/v1`:** the names of spec/05 (lines 242 to 266) on the same Actions, for the patient's side of 16a and 16b. The doctor's API comes with WP-35. `Idempotency` where the table says so.

**Live channels** (spec/05 section 5): `private-consults.{consult_id}` with `consult.state_changed`, `.ring`, `.ring_declined`, `.message_created`, `.file_shared`, `.recording_started`; ids and states only. Who may listen = `MayEnter`, plus the doctor. `.doctor` stays for WP-20.

**Notices:** "join soon" (10 minutes before), "your doctor is calling" (in-app and SMS), "the doctor is gone, we hold your time", "your recording is ready", "request approved, refused". No word about illness or speciality.

## Files that change, and their one owner

All NEW unless marked. Module path `app/Modules/Calls/`.

| Files | Owner |
|---|---|
| Three migrations; `Enums/*`; `Models/*` MODIFIED; factories | lead |
| `Support/LiveKit/{CallServer,CallToken,RoomView,HookSignature}.php` (six calls: create, delete, list, remove, change a right, look; and start, stop, list for the recorder), `tests/Support/FakeCallServer.php` | lead |
| `Support/{MayEnter,CallStates,CallProblem,PersonInCall}.php`, `Contracts/RecordingBasis.php`, `Support/MayWatch.php` | lead |
| `Actions/{OpenConsult,MoveConsult}.php`, `Support/RecordingModeFor.php`, `Contracts/ServesConsult.php` (from WP-12) MODIFIED | lead |
| `CallsServiceProvider.php`, `routes/*.php` with names and empty controllers, `Policies/*`, `Broadcasting/ConsultChannel.php`, `README.md` MODIFIED | lead |
| `Core/Files/{PieceCipher,Encryption,Bucket,FileStore,ObjectPath}.php`, migration line for `files.encryption` | lead (16b) |
| `infra/local/compose.yaml` (LiveKit 1.14.1, Egress, bucket, volume), `infra/local/livekit/*.yaml`, `scripts/setup-local.ps1`, `config/{services,core,horizon,queue}.php`, `Core/Health/Checks/{CallServerCheck,RecorderCheck}.php` | lead |
| `settings-catalogue.php`, `permission-matrix.php` (no new key), `person-data-map.php`, `RateLimits.php`, `QueueName.php`, `routes/{console,channels}.php`, `NotificationTemplateSeeder`, `ConsentDocumentSeeder` (`invitee_call`, draft), words `lang/json/{call,call_errors,recording,quality}` file names, `calls-pages.d.ts` | lead, step 1 of each half |
| **A `room`** `Actions/Room/{AskToken,OpenGate,EndCall,Leave,TakeOver}.php`, `Jobs/{LookAtRoomJob,LookAtRoomsJob}.php`, `Http/Controllers/{TokenController,LiveKitHookController}.php`, `Support/CallTablePresence.php` (binds `CallPresence`) | A |
| **B `patient-page`** `resources/js/kit/call/{room,devices,people-strip,network-bar,ring,ended}.tsx` and their hooks, `pages/patient/calls/{call,code}.tsx`, `Http/Controllers/Patient/*`, words `call` | B |
| **C `doctor-page`** `pages/console/calls/{call,enough}.tsx`, `kit/call/{checklist,doctor-bar}.tsx`, `Actions/{Ring,Checklist,Enough,CallAgain}`, `Jobs/{RingJob,HoldOverJob}.php`, `Http/Controllers/Console/*` | C |
| **D `beside-the-call`** `Actions/{Chat,Papers,Invite,Numbers}/*`, `kit/call/{chat,papers,invite}.tsx`, `pages/admin/consults/*` | D |
| **E `recorder`** `Actions/Recording/{StartTrack,StopTracks,SpokenConsent,DeletePart}.php`, `Jobs/{SealTrackJob,BringBackupInJob,DeleteOldRecordingsJob}.php`, `kit/call/spoken-consent.tsx` | E (16b) |
| **F `watching`** `Actions/Watching/*`, `Jobs/{ComposeReplayJob,ClearReplaysJob}.php`, `kit/call/two-films.tsx`, `pages/patient/recordings/*`, `pages/console/recordings/show.tsx`, requests | F (16b) |
| **G `quality-and-rules`** `Actions/Quality/*`, `Jobs/DrawSampleJob.php`, `pages/admin/{quality-reviews,recording-rules,recordings}/*` | G (16b) |
| `DataRights/{CallSection,OpenCallBlocker}.php`, `database/sample/CallSample.php` | D (16a), F (16b) |

`livekit-client` 2.26.3 (Apache-2.0) is the only new package; `@livekit/components-react` is not taken, because its look and its words are not ours. It is loaded on the call pages alone.

## Order of work

**0. Before anything (lead).** WP-12 on `main`; Joy: "accept plan"; LiveKit 1.14.1 in the compose file and its check green. **Two real phones, one afternoon, with a page of 100 lines** (list below): this can change decisions 14, 16 and 30, so it comes first. Answers into `verify-WP-16.md`.

**1. Lead alone (16a):** migrations, `CallServer` with its stand-in, `MayEnter`, states, doors, routes, all words of the shared lists. Failing tests first, races C1 to C4, C6, C9, C10 red with the wrong shape.

**2. Side by side,** each in an own worktree, own test database: A `dorodi_test_wp16a_a`, B `..._b`, C `..._c`, D `..._d`. B and C work against the stand-in; A alone uses the real LiveKit of its own container.

**3. Stitching (lead),** two browsers with made-up camera (`--use-fake-device-for-media-stream`), then two phones. `verify-WP-16a.md`, verifier in a fresh context, pull request.

**4. 16b, cut from `main`:** lead: `PieceCipher`, bucket, recorder, `MayWatch`, the locked container (or taken from WP-23), races C5, C7, C8. Then E `dorodi_test_wp16b_e`, F `..._f`, G `..._g`. Stitching, phones, verify, pull request.

Rules for every group: as in plan-WP-12 ("Rules for every group").

## Proof

Failing test first. `PHP` = `php artisan test` in the image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| Every rule of the three migrations refuses a bad row and lets a good one through; the way back with rows inside | `PHP tests/Feature/Schema/Wp16SchemaTest.php` |
| Races C1 to C10 | `PHP tests/Feature/Schema/Concurrency/Wp16RaceTest.php` |
| Each query uses its index | `PHP tests/Feature/Schema/IndexUseTest.php --filter=Wp16` |
| The token: exact rights for each role; nothing left out; none for supervisor, stranger, ended link, child alone, locked doctor | `PHP tests/Feature/Calls/TokenTest.php` |
| Notices: wrong signature, changed body, old, twice, backwards, none at all: the tables end the same | `PHP tests/Feature/Calls/HookTest.php` |
| The gate does not open one condition short, each condition alone; **the browser of the patient gets no sound before it** | `PHP tests/Feature/Calls/GateTest.php`; `npx playwright test calls/gate` |
| Presence: there, gone, unknown (server away, look too old); a no-show is never written on "unknown" | `PHP tests/Feature/Calls/PresenceTest.php` |
| Break of 5 and of 25 seconds, held time over, "no", "yes", no answer; each amount owed | `PHP tests/Feature/Calls/BreakTest.php` |
| Second device: the first says so and stays out | `npx playwright test calls/two-devices` |
| Invitation: wrong five times, too late, another account, terms not ticked | `PHP tests/Feature/Calls/InviteTest.php` |
| Weak network: picture off, sound stays (network made slow in the browser) | `npx playwright test calls/weak` |
| **In the call in under 5 seconds:** from "Join" to the first sound, ten times, the slowest counts | `npx playwright test calls/time` |
| The real recorder: a call of 60 seconds gives four files, each as long as its track, sound within 0.2 seconds of the picture | `PHP tests/Feature/Calls/RecorderTest.php` (group `recorder`) |
| Recorder dies, store away, store full, answer lost: no silent gap, no track twice, nothing in clear after 15 minutes | `PHP tests/Feature/Calls/RecorderTroubleTest.php` (group `recorder`) |
| **What lies in the store is not readable:** the bytes of a sealed track hold no "OpusHead" and no "ftyp"; one changed, moved or missing piece is refused | `PHP tests/Unit/Core/Files/PieceCipherTest.php`, `PHP tests/Feature/Calls/SealTest.php` |
| Consent by voice: yes, no, too late, mode off; after a "no" no file exists anywhere | `PHP tests/Feature/Calls/SpokenConsentTest.php` |
| Who may watch: every role, every reason, one second before and after the 7 days, sound only | `PHP tests/Feature/Calls/WatchTest.php` |
| No way to a whole file; every view has its line first | `PHP tests/Feature/Calls/NoDownloadTest.php` |
| CR-10: one speciality to sound only, its next consult has no picture; the one after the rule is ended has one | `PHP tests/Feature/Calls/ModeRuleTest.php` |
| Sample: share, never the own consult, nobody there; points; closed for ever | `PHP tests/Feature/Calls/QualityTest.php` |
| Strangers on every route; no name in the logs of LiveKit and Egress | `PHP tests/Feature/Calls/CallIdorTest.php`; `scripts/check-call-logs.ps1` |
| My data, erasure, open call | `PHP tests/Feature/Calls/RightsTest.php` |
| Rules of the house, types, static checks, pages in Bangla at phone width | `PHP tests/Architecture`; `npm run types:check`; `vendor/bin/phpstan analyse`; `npx vp test run --project browser resources/js/kit/call` |
| Everything | `check.ps1`, by the lead |

### What only two real phones can show (before the merge of 16a)

1. iPhone and Android, one on a mobile network, one on WLAN, then both on two different mobile networks: does the call come about, and by which way (UDP, TCP, TURN)?
2. The phone rings (an ordinary call) in the middle; the screen is locked; the page goes to the background and comes back.
3. The phone is turned round: does the picture stand right for the other, **and does the recording play to the end?**
4. The iPhone's own echo cancelling with the loudspeaker; a headset is plugged in and out.
5. From WLAN to mobile network while talking.
6. The two films side by side on an old iPhone.
7. Battery and warmth after 15 minutes; how much data was used.

The same in Barguna, on the networks people have there: WP-26.

## Rollback

- **The door:** NEW setting `calls.enabled`. Off: no new tokens, running calls go on, bookings say "calls are not possible at the moment", nobody is written as a no-show.
- **16a:** revert, `migrate:rollback` to 016000 (tried with rows). WP-12's "unknown" and "practice" come back.
- **16b alone:** with real patients never by going back: without the recorder no call. Old code cannot read sealed pieces, so `FileStore` with `PieceCipher` goes out one release before the first sealed file.
- **LiveKit back to 1.13:** possible (nothing of ours depends on 1.14), but it opens the holes again.
- **What cannot be undone:** a recording that was deleted after a "no", a view, an SMS.

## Risks

1. **Real phones behave otherwise than the test browser.** The iPhone above all. Guard: step 0 with two phones before the build, not after.
2. **The recorder is one machine.** It is full or it dies: see decisions 23, 25, 26. It never runs on the machine of the database in the real operation.
3. **The size is L and touches WP-12, WP-17, WP-19, WP-20.** Guard: the interfaces below are fixed first; two pull requests.
4. **The network in the country** is measured by nobody yet. Guard: numbers per call from the first day (20), the test in Barguna, the way to a TURN on port 443 prepared.
5. **Two films that run apart.** Guard: the sound of the doctor is the clock, corrected above 0.2 seconds; the test measures it.
6. **WP-23 and WP-16 need the same locked container.** Guard: whoever is first builds it, the lead decides the order before step 1 (32).
7. **Examinations on film** are the most delicate data we have (C-11). Joy decided for picture as the default (CR-10). The doctor can ask the patient to switch the camera off; admin can set "sound only" for a speciality with one row.

## Where the documents disagree, and what this plan follows

| Point | One says | Another says | We follow |
|---|---|---|---|
| Room | spec/03 l. 668, spec/05 l. 610: one per consult | LiveKit: tokens are not taken back when self-hosted | one per try (2) |
| Identity | spec/05 l. 617: person plus device, name as display name | same | place of the person, no name (3, 4) |
| `canSubscribe` | spec/05: true from the start | FR-CALL-09: recorded from start to end | false until the gate (8) |
| Data channel | spec/05: allowed "for signalling" | nothing uses it | off |
| Who steers rooms and recorder | build-readiness l. 35: the Python service | that service comes with WP-20 | PHP, nine small calls, measured working |
| Hash of a recording | spec/03 l. 673: when `egress_ended` arrives | a notice carries no hash and may never come | when we seal it (27) |
| Replay | spec/05 l. 262: HLS address for 5 minutes | plan-WP-10 24a: pieces of 1 MB | pieces |
| Lock of recordings | `Bucket.php` l. 26 to 29, spec/01 9.1: the storage does it | Garage: 501 | we do it (27, 28) |
| `secure_copy` | `recording_requests`, spec/03 | "no download for any role" | not built (36) |
| Versions | build-readiness l. 34: LiveKit 1.13.11, Egress 1.15.0 | security release 1.14.0 | 1.14.1 and 1.16.0 |
| Retention jobs | build-readiness l. 115: WP-25 | BR-07 belongs to FR-CALL-09 | the job for recordings here, all others there |

## Change requests (the lead decides)

- **CR-16-01: raise LiveKit to 1.14.1 now, as its own small change,** not with WP-16. The local server listens on 127.0.0.1 only, so there is no danger today; it must not reach a server in this state.
- **CR-16-02: the same false belief for five other buckets** (`Bucket.php` line 35). Our proposal: `ClinicalDocs` (prescriptions) goes to `Envelope` with WP-17; `Backups` are sealed by their own tool (WP-25); `HealthVideos` are meant for the public, their originals not: `Pieces` once 16b is there; `Staging` lives for hours: `Envelope`. And the disk of the real server encrypted as a whole.
- CR-16-03: a room per try, `canSubscribe` false, no names at LiveKit (spec/03, spec/05).
- CR-16-04: `recording_replays` without purpose and HLS; `quality_reviews` with empty points while handed out.
- CR-16-05: PHP steers the rooms (build-readiness line 35).
- CR-16-06: TURN on port 443 with a second address: decided after the network test.

## Interfaces: what the next packages may rely on

- **WP-12** gives: `OpenConsult`, `MoveConsult`, `RecordingModeFor`, `ServesConsult`, `CallPresence`, `FinishPatient`, `CancelBooking` for the system, the booking states. WP-16 binds `CallPresence` (`doctor`, `patient`, `both`, `nobody`, `unknown`, each with the time) and `ServesConsult`, and takes out "practice: end".
- **WP-13:** two more reason words in `bookings.refund_reason`: `call_not_enough`, `consent_refused`.
- **WP-15:** the SMS "your doctor is calling" goes through its sender; binds `RecordingBasis` for complaints.
- **WP-17:** `consults.status = 'ended'` is the start of its work; `consults.video_seconds` (12); `ChecklistState::open(consult)`; it closes the consult. Notes may be written while the call runs.
- **WP-19:** the call as a component `kit/call/room` with no page around it; `DoctorCallState`; the event `ConsultCallEnded`.
- **WP-20:** `ListenerToken::for(consult)`: hidden, may hear, may not send, only after the gate, only when `AiListeningStatus` said yes at the start and `DoctorConsentStatus` holds; the map from track to person and role; the events `ConsultCallStarted`, `ConsultCallEnded`, `AiListeningChanged`, at which the listener is removed. Its text lines use the clock of the recording (`offset_ms`), so a line can open the recording at its place. If the listener fails, the call goes on.
- **WP-23:** the locked container is shared (32); `FreeRoom` is asked here too.
- **WP-24:** the health worker's way in; the incident as `RecordingBasis`; the monthly list of staff views.
- **WP-25:** ports and names (40, 41), encrypted disk, `intake` in no backup, monthly update of LiveKit and Egress, their logs 7 days.
- **WP-30:** the same routes under `/api/v1`; the ring with a closed app; the token call stays as it is.

## For the medical lead

1. Which words does the doctor use to ask for the consent by voice, and for the camera off during an examination?
2. Should some specialities start with sound only (skin, women's health)? Joy's default is picture everywhere; one row changes it.
3. The five questions of the quality review: are they right? How many points are too few?
4. What must a doctor do when the patient is in danger during the call? Our page has 999 and the address of the patient at hand.
5. May a consult go on when the adult leaves the call of a child?

## For the lawyer, before real patients

1. Is the text about the recording enough for the law on recording talks (Telecom Act s. 71), for all who are in the call, also for the child and for somebody who walks through the picture?
2. How long must picture and sound be kept, and may the picture go earlier?
3. May staff watch recordings for quality without asking each time?
4. The sign "AI is listening" is off by default (Joy, D1). Is the tick at sign-up enough?
5. What do we hand out when a court or the police asks?

## Measured (24 Dec 2026, this PC, containers and a network of our own, no port, nothing shared)

LiveKit 1.14.1, Egress 1.16.0 (3 processors, 2.5 GB allowed), Garage 2.6.0, Valkey 9.2.1. "People" are LiveKit's own command-line program with a made-up film of 960 x 540, 24 pictures a second, about 900 kbps, and noise as sound with 32 kbps. Steered by plain PHP without a library. Scripts and logs: `wp08-scratch/p16` (`first.log` to `fourth.log`).

**The two facts the lead asked for**

| Fact | Proof |
|---|---|
| We run LiveKit 1.13.11, and there is a security notice for it | `infra/local/compose.yaml` line 90: `image: livekit/livekit-server:v1.13.11`; the start line of our running container: `"version": "1.13.11"`. Release v1.14.0, 2026-12-10T08:41:17Z: "It fixes security issues and adds limits on untrusted input (#5335) ... We recommend that deployments on v1.13.11 or earlier upgrade." Pull request 5335, heading "Server crashes": "A publisher could crash the server process with one crafted packet or message. The panic was not recovered, so every room on the node was dropped." |
| Garage keeps our recordings in clear | `app/Core/Files/Bucket.php` line 35 gives `Recordings` the value `Encryption::Bucket`; `Encryption.php` line 13: "Only the storage's own server-side encryption"; no line of our code asks the storage for any encryption (`git grep` for BucketEncryption, ServerSideEncryption, SSECustomer: nothing). Garage 2.6.0 with our own `garage.toml`: `GetBucketEncryption` and `PutBucketEncryption` answer `501 NotImplemented, Unimplemented action`. A file sent with `x-amz-server-side-encryption: AES256` gets 200, and no answer names an encryption. **And the proof on the disk:** we recorded a made-up film, read it back through the front door, and looked into Garage's data folder. The first MB of the film lies there byte for byte, in a file of its own; sound files are recognised by their word `OpusHead` |

**One call, two people, four recordings**

| What | Result |
|---|---|
| Call server | 11 to 19 percent of one processor, 32 MB |
| Recorder | 22 to 34 percent of one processor, 207 MB |
| Size | picture 9.84 MB in 85.5 seconds (921 kbps), sound 0.30 MB in 87.5 seconds (28 kbps). **Two people, 15 minutes: 213 MB; one hour: 0.85 GB; 100 consults a day: 21 GB a day, 7.8 TB a year** |
| From our question to the first written second | 0.25 to 0.59 seconds in 41 of 47 recordings; 1.7 to 3.3 seconds in the six that came first after a recorder was newly set up. So the recorder is warmed up with a short recording of nothing after every start |
| When the notice about it arrives | mostly after 0.3 to 1.9 seconds, but 15 to 27 seconds when other notices hang before it. **So the gate asks Egress itself four times a second and does not wait for the notice** |
| Opening the gate (`UpdateParticipant`) | 5 to 18 ms; the sound is there after 0.06, the picture after 0.14 seconds |
| A second device of the same person | the first is out at once with `DUPLICATE_IDENTITY`; its two recordings end cleanly; the new device has new tracks and needs new recordings |

**Trouble, made on purpose**

| What we did | What happened | What follows for us |
|---|---|---|
| Notices answered with 500 for 12 seconds | the same id comes again after 1, 2, 4, 8 seconds; the later ones wait behind it | decision 9 |
| The same for 150 seconds | each notice is tried 5 times in about 15 seconds and then given up. The others wait behind it. We never heard of the patient's picture | the look every 15 seconds is needed, not a luxury |
| **The recorder killed in the middle** | **nothing is left:** no file in the store, none in the recorder after its new start. It writes to its own disk and sends the file only at the end. And `ListEgress` said `ACTIVE` with size 0 for good, still three minutes later | decisions 22, 23 |
| The recorder is asked to stop (`docker stop`, 90 seconds allowed) in the middle of a call | it waited until the patient had left, 26 seconds, sent both files, then ended | a release waits for it (23) |
| The store away when a recording ends | after 8 seconds the file lies in the recorder's `backup` folder; the answer says `backup_storage_used: true` | decision 27 |
| A key that may only write | enough for Egress | decision 27 |
| 12 recordings asked within seconds | the first 4 started at once; of the next 8, six had to wait 2.5 to 14 seconds for an answer. The recorder was not busy (60 to 90 percent of ONE of its three processors, 260 MB): it counts every recording with 0.5 to 1 processor and 1 GB in advance | with the measured costs in its settings (`track_cpu_cost` 0.15, `track_memory_cost` 0.1 and the two for sound) 12 questions were answered in 0.06 to 0.22 seconds each; 81 percent of one processor, 259 MB. These values go into the Egress settings, with one test that 12 start at once |
| PASSTHROUGH in small pieces (HLS) | refused: 400 "invalid field: passthrough output" | decision 23 |

**Two pieces put together** (`p16/join.sh`, in a throw-away container): the picture is copied, never made new; 1,034 pictures, no step larger than one picture (0.042 seconds); ffmpeg reads the film to the end without an error. **Not proven:** that picture and sound fit to 0.2 seconds. Our film had no clock in it. The builder's test uses a film with a clock and a beep.

**Is a recorder dead?** Killed at 14:02:49, its place in the room was gone at 14:03:09, and a notice `participant_left` came for it. (`ListEgress` cannot be used for this: see the row of the killed recorder.)

**The recorder runs without any extra right** (`--cap-drop ALL`, `no-new-privileges`), because it never starts its built-in Chrome for single tracks. Its image has 3.81 GB.

**What was not measured:** real phones, mobile networks, TURN, more than 6 people at once, one hour without a break, the time from "Join" to the first sound in a real browser. Each has its place in "Proof" or in the list for two phones.

**How many at once.** Counted from these numbers, not tried: this PC carries about 10 calls beside its other work (4 to 5 processors). A server with 8 processors for the calls alone carries about 14 calls with all their recordings at 70 percent; two thirds of that is the recorder. The load is tried in 16b with 20 rooms (own group, not in the daily run).

## What recording costs

For 100 consults a day of 15 minutes, 213 MB each. Per month, once the time is full:

| We keep | Lies there | Compared with prices outside |
|---|---|---|
| picture and sound 5 years (as decided, BR-07) | 39 TB after 5 years, 7.8 TB after the first | about 33,600 to 90,000 BDT; after the first year 6,700 to 18,000 BDT |
| picture 1 year, sound 5 years | 8.7 TB | about 7,500 to 20,100 BDT |
| picture 90 days, sound 5 years | 3.0 TB | about 2,600 to 6,900 BDT |

Prices read on 24 Dec 2026: Hetzner Object Storage (6.49 euro with 1 TB, then 0.0087 euro per TB and hour, without VAT) and Cloudflare R2 (0.0185 dollar per GB and month); Bangladesh Bank: 1 euro 133.45 BDT, 1 dollar 124.91 BDT. Our files lie on our own server; there the disk is what ends. A copy for safety costs the same again.

## Questions for Joy

Three. Each has our recommendation; "default" is a full answer. The modes (CR-10), 7 days, stream only, who may watch (DR-23) and the sign for the AI (D1) stand as you decided.

1. **How long do we keep the picture of a call?** You decided 5 years for recordings. The sound is small; the picture is nearly the whole cost. For 100 consults a day:
   - (a) Picture 1 year, sound 5 years. About 7,500 to 20,100 BDT a month. **Recommended,** if the lawyer agrees.
   - (b) Both 5 years. It grows to about 33,600 to 90,000 BDT a month.
   - (c) Picture 90 days, sound 5 years. About 2,600 to 6,900 BDT a month.
   - It stays a setting. Until your answer both stay 5 years.
2. **The recorder does not work. May the consult go on?** You want every call recorded from start to end. But a patient may need the doctor now.
   - (a) We try for 30 seconds. Then the doctor may start without a recording. Both see "This call is not recorded", the office is told at once. When the recorder fails in the middle, the call goes on in the same way. **Recommended.**
   - (b) No recording, no call. The time is held; if it does not work after 15 minutes, all the money goes back.
3. **Does the doctor see the points of the quality review?**
   - (a) Yes, the points and the remark, without the name of the reviewer. **Recommended:** nobody gets better without knowing.
   - (b) Only the medical lead sees them and talks to the doctor.

**Told to you, say no if you disagree:**
- **Nobody can stop the recording during a call.** Who does not want it ends the call. For an examination the doctor can ask the patient to switch the camera off.
- **When the doctor's line breaks and the doctor does not come back in 15 minutes,** all the money goes back by itself (your setting "not enough service": everything).
- **A patient can use one device at a time.** The second one takes the call over from the first.
- **On the website a call rings only while our page is open.** Otherwise an SMS comes. Real ringing comes with the app.
- **After the 7 days the patient gets a new look for 3 days when you approve,** no file. A file that has left us cannot be taken back.

## Gate

- [ ] Plan review R1 in a fresh context; findings folded
- [ ] The lead: CR-16-01 to CR-16-06; which package builds the locked container first (32)
- [ ] Joy: questions 1 to 3
- [ ] Joy: "accept plan"
- [ ] WP-12 on `main`
- [ ] Step 0: two real phones, answers in `verify-WP-16.md`

Before real patients (not before the build):

- [ ] The lawyer: the five points; `invitee_call` and the words about the recording read
- [ ] The medical lead: the five points
- [ ] Encrypted disk, TURN, the recorder on a machine without the database (WP-25)
- [ ] The network test in Barguna

## Pages read (all on 24 Dec 2026)

docs.livekit.io: "Webhooks and events", "Tokens and grants", "Connecting", "Ports and firewall", "Self-hosting: Egress", "Egress API", "Benchmarks". GitHub: livekit/livekit releases 1.14.0 and 1.14.1 and pull request 5335; livekit/egress README and release 1.16.0; livekit/client-sdk-js README, release 2.26.3 (8 Dec 2026) and `DefaultReconnectPolicy.ts`; livekit/components-js; agence104/livekit-server-sdk-php 1.3.5. Licences of server, Egress and browser library: Apache-2.0. Garage reference manual: "S3 compatibility", "Configuration", "Monitoring".
