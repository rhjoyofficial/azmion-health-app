# Plan: WP-16 Calls (video and sound, recording, replay, quality review)

- Change id: 0001-health-app-build, WP-16 (reads build-readiness.md line 106; requirements.md FR-CALL-01 to 12, FR-ACC-04, 05, 07, 18, FR-DOC-07, FR-ADM-05, BR-06, BR-07, DR-05, DR-07, DR-08, DR-23, CR-07, CR-10, NFR-04; spec/01 to 06 and 08; plan-WP-12.md; plan-WP-23.md)
- Status: **ACCEPTED 26 Dec 2026** (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable"). What follows is the state before that word. reviews R1 and R2 folded on 24 Dec 2026 (tables at the end). The lead has read the changed lines on 25 Dec. **Waits for Joy: three questions.** No code.
- Code read: branch `plan/wp-12` at 3a18d406, paths under `apps/server`; the playing in pieces (`playLink`, `play`) on `wp/12-r4-join`. WP-12 is a plan today, not code: what this plan takes from it stands in "Interfaces".
- Measured on 24 Dec 2026 with LiveKit 1.14.1 and Egress 1.16.0 in containers of our own, with made-up pictures (see "Measured").
- Branch for the build: `wp/16-calls`, after WP-12 is on `main`.
- Size: L. **Two pull requests: 16a the call, 16b the recording** (with the spoken consent, which needs the recorder, replay, requests and quality review). 16a alone is for practice only: two locks in the code refuse every call on a real website until 16b is there (8).

## What you get at the end (plain words)

**The patient joins.** Ten minutes before the time a button "Join" appears. The page asks for the camera and the microphone and shows the own picture. The network is tried out. Until the doctor presses "Start" nobody hears, sees or records the patient. If the camera does not work, the patient can talk without a picture. Without a microphone there is no call, and the page shows how to switch it on, for this phone.

**The doctor calls.** The doctor reads the form and presses "Start". If the patient is already waiting, they see each other within a few seconds. If not, the patient's page rings. After 30 seconds without an answer the patient gets an SMS (as soon as our SMS service is live).

**Who is speaking.** The patient sees the doctor's name, degree and BMDC number. The doctor sees the patient's name, age and sex, and everybody who is in the call. Nobody can be in the call without being shown. A supervisor cannot join.

**Family.** For a child an adult who looks after the profile must be in the call. The patient can invite a family member who has an account, with a code of six digits. A link alone lets nobody in.

**A bad network.** When it gets weak, the picture goes first and the sound stays. When it breaks, the page tries for 20 seconds by itself. If the doctor is gone, the time is held for 15 minutes and the doctor can call again. After every broken call the doctor answers: did the patient get enough? "No" leads to a new call or money back. If the doctor does not answer, a clock ends the waiting. What only a person can decide goes on a list for the office, with a reminder.

**Recording.** Every call is recorded from start to end, on our own server, with picture and sound of each person in files of their own. Nobody hears anybody before the recorder runs. When a phone changes its network in the middle, the page says "Recording starts again" and the voice comes back at most 3 seconds later. Both are told at the start: "This call is recorded." The files are locked with a key; who steals the disk sees nothing.

**Consent by voice.** When a caregiver or a health worker booked and the patient could not tick, the doctor asks aloud. The patient says yes on the recording. If the patient says no, the recorded part is deleted, the call ends and all the money goes back.

**Watching again.** The patient can watch the recording for 7 days, on our page only, after entering the PIN. There is no download. The doctor of the consult can watch it as long as it exists. After 7 days the patient can ask for it; one member of staff approves, another delivers.

**Quality.** Every night the computer picks 5 of 100 consults. The medical lead watches them, gives points and writes a remark. Every view by staff needs a reason and leaves a line. Operations and supervisors get the sound only.

**What does not come here:** ringing when the browser is closed (that needs the phone app), the computer that listens and writes (WP-20), the prescription (WP-17).

## What can be changed without a rebuild (plain words)

Joy's condition of 26 Dec 2026 is that this must scale and stay changeable. So this is how hard each change is:

- **By a setting, at once, by an admin:** stop and start calls (`calls.enabled`), how early somebody may join, how many people fit in a call, how good the picture is, how long the time is held after a break, how many minutes are "enough", how long a recording is kept and may be watched, how many of 100 calls are judged and with which questions
- **By a row of data, on a page of the office:** "sound only" or "no recording" for a speciality or a kind of consult
- **By a line in the configuration, no code:** more workers for the recordings, a bigger or another call server of the same make, the place where the recordings lie. Our own disk today, a storage company tomorrow, without moving the prescriptions (27)
- **A part of it anew, some weeks:** another call technology in the place of LiveKit. The address is a setting, but the tokens, the look at the rooms, the recorder and the call page speak its language. Consents, ends, money, recordings already made and who may watch would stay
- **Hard on purpose:** that nobody hears or records before consent, that every view leaves a line, that nobody can enter unseen, that recordings are sealed. These protect people
- **Said honestly:** a second country is a rewrite, not a setting (law on recording talks, the medical council's number on the page, the time of Dhaka); we would set up a separate installation for it. The same holds for a second company: one office, one list of who may watch

What has to be done when we grow stands in the table "When we grow" at the end.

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
| **One Valkey for everything** | `infra/local/livekit/livekit.yaml` (`address: valkey:6379`), `.env.example` lines 30, 47, 49, 56 | queue, sessions, cache and LiveKit share it, without a password. The recorder would share it too: decision 21 |
| Notices from outside | no route takes one yet | the first; its signature check is in decision 9 |
| **How recordings are locked** | `app/Core/Files/Bucket.php` line 35: `Recordings` is `Encryption::Bucket`, "only the storage's own encryption" (`Encryption.php` lines 13, 14) | **our storage has none.** Shown in "Measured"; decision 27 |
| Playing in pieces | `FileStore::playLink()`, `play()`, `isPlayed()` (line 677: only buckets that are played, and never an envelope) | used, with one more kind of lock |
| `EnvelopeCipher` | readable only from the beginning | not usable for jumping in a film |
| `RecordConsent` | `Accounts/Actions/Consent/RecordConsent.php` lines 61 to 81, 124, 140 | knows `doctor_verbal` and asks for the place in the recording. **As giver it takes only the person or a family manager,** never the doctor; it has no place for the doctor who heard it (24) |
| `AiListeningStatus`, `AiListeningChanged` | Accounts | asked again when the call starts |
| `DoctorConsentStatus` | `Doctors/Support/DoctorConsentStatus.php` line 15 | a doctor without the consent of the onboarding gets no token |
| `PinResetCooloff` | `Foundation/Support/PinResetCooloff.php` line 17 | 24 hours after a reset of the PIN no recording is shown |
| `IdleTimeout` | `sessions.staff_idle_minutes` (30); questions with `X-Dorodi-Poll` do not count as use | a doctor would be signed out in the middle of a long call: decision 18 |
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
| `call_sessions` | `opened_by_role`; `gate_opened_at`, `gate_reason` (`recording`, `mode_off`, `without_recorder`, `practice`) set together; `last_seen_at` (last time the call server answered about this room); `closed_at` (room deleted there) | the gate (8), "unknown" for no-shows (11), finding forgotten rooms |
| `call_sessions` | `together_seconds integer NOT NULL DEFAULT 0`; `decide_until`, `decided_at`, `decision` (`enough`, `not_enough`, `called_again`, `cancelled`, `to_office`), `decided_by` FK users or `decided_by_system`, the last four set together; only `to_office` may be replaced, once, by the office; `doctor_statement` (`enough`, `not_enough`) with `doctor_statement_note` and `doctor_statement_at` | **the clock of the one open question.** `call_drops.hold_until` cannot be it: `call_drops_hold_check` allows it for the doctor only (`2026_12_13_000610` line 120). "Together" of a consult is the sum over all its rooms. The statement is what a doctor says after the clock has run out |
| `call_sessions` | partial UNIQUE (`consult_id`) `WHERE ended_at IS NULL` | one open room per consult, held by the database |
| `call_sessions` | `end_reason` gets `consent_refused`, `consent_withdrawn`, `time_limit`, `before_gate` | four ends that exist |
| `call_participants` | partial UNIQUE (`call_session_id`, `user_id`) `WHERE user_id IS NOT NULL` | one person, one place |
| `call_participants` | `connected boolean NOT NULL DEFAULT false`, `token_at`, `tried_at`, `tried_reason`, `seen_at`, `removed_at`, `removed_reason`, `video_seconds integer NOT NULL DEFAULT 0`, `device_session_id` | who is there now; who wanted to come in and was never seen (11); who was taken out; seconds of picture (12); which device |
| NEW `call_rings` | `id`, `call_session_id` FK, `rung_by` FK users, `rung_at`, `sms_at`, `answered_at`, `declined_at`, `ended_at`; at most one of the last three "answers"; partial UNIQUE (`call_session_id`) `WHERE ended_at IS NULL` | the proof that the doctor called; one ring at a time; one SMS per ring |
| NEW `call_look_gaps` | `call_session_id` FK or NULL (NULL = no room was open), `reason` (`silent`, `door_shut`), `started_at`, `ended_at` (empty only while the door is shut) | more than 60 seconds between two good looks, whether the call server or our own job stood still; or nobody could come in, because the switch or the lock of 16a was shut: "unknown" instead of a no-show (11) |
| NEW `call_look_state` | one row per call server: `node` text, primary key (its name from `config/services.php`; one today, `main`), `last_good_at`, `livekit_started_at` | the look before this one, also when no room is open; a new start of LiveKit (10). With a second server the new start of one says nothing about the people on the other |
| `call_drops` | partial UNIQUE (`call_session_id`, `party`) `WHERE reconnected_at IS NULL AND outcome IS NULL` | one open break per side; its `outcome` follows from `call_sessions.decision` |
| `call_invites` | `wrong_tries smallint NOT NULL DEFAULT 0`, `terms_version`, CHECK `accepted_at IS NULL OR terms_version IS NOT NULL` | six digits need a limit; the terms were ticked |
| `consults` | `RowVersion` is not used here: the call moves too often. `service_outcome` needs `service_outcome_note` when it is `not_enough` (CHECK) | "no" needs a sentence (DA-21); when the system decides, it writes a fixed one |
| `bookings` | refund words of plan-WP-12 decision 29 plus `call_not_enough`, `consent_refused`, `call_not_started` | the first two exist in `refunds_reason_code_check` already (`2026_12_13_000910` line 252); `call_not_started` is NEW, the word of the system when no call came about ("Every end", row 4). WP-13 adds it there |
| `consent_records` | `heard_by_doctor_id` FK doctors; CHECK it is set exactly when the method is `doctor_verbal` | who heard the spoken yes (24) |

**`016010_extend_recording_tables.php` (16b)**

| Table | Column or rule | Why |
|---|---|---|
| `recordings` | `gap_ms bigint NOT NULL DEFAULT 0`, `keep_from_ms` (only for "consent by voice, mode off") | "partial" says how much is missing |
| `recordings` | status `not_recorded`; CHECK it carries `not_recorded_reason`. Tracks that failed may stand beside it; the first one that runs turns it back into `recording` | decision 26: a call without the recorder leaves a row, not silence |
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
| "Waits for the office" | NEW `consults_no_outcome_index (ended_at) WHERE ended_at IS NOT NULL AND service_outcome IS NULL` (a closed consult still waits, plan-WP-17 decision 24) |
| Open questions whose clock has run out | NEW `call_sessions_decide_index (decide_until) WHERE decide_until IS NOT NULL AND decided_at IS NULL` |
| A hole inside a judged window | NEW `call_look_gaps_session_started_index (call_session_id, started_at)` |
| Rings to end | the partial UNIQUE of `call_rings` |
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
| Recorder | 32 recordings, **and all 32 start in the same minute, at the full and the half hour** (25): 3 processors, 1 to 3 GB | 300 recordings, about 22 processors: **three machines of their own** | about 30 machines |
| Files | 21 GB a day | ten times | a storage of its own |
| Database | 20 rows a minute of numbers | 150 | 1,500; month tables carry it |
| The look every 15 seconds | one job per room, on the queue `calls` with workers of its own from the first day (10) | the same job for 20 rooms at once | more workers for `calls` |

Counted from "Measured", where three calls with twelve recordings took about 1.2 processors together.

**What breaks first is the disk, then the recorder.** The health page shows both before that (25, 39).

## Decisions

### Rooms, people, tokens (16a)

1. **LiveKit is raised to 1.14.1 before anything else.** We run 1.13.11 (`infra/local/compose.yaml` line 90; the running container says `"version": "1.13.11"` in its start line). LiveKit 1.14.0 of 10 Dec 2026 "fixes security issues" and says: "We recommend that deployments on v1.13.11 or earlier upgrade" (github.com/livekit/livekit, release v1.14.0, read 24 Dec 2026). Its change 5335 names two that hit us directly: "Clients could choose their own identity", and "A publisher could crash the server process with one crafted packet or message ... every room on the node was dropped". 1.14.1 is of 16 Dec 2026. The upgrade is step 0 of this package, one line, its own small commit (CR-16-01).
2. **A room is one try to call, not one consult.** Its name comes from `call_sessions.id`. spec/03 section 11 and spec/05 section 4 name the room after the consult. Reason: a new room for every call-back makes all older tokens worthless at once, for everybody. `room.auto_create` is off, so a token cannot open a deleted room again. Inside a room LiveKit takes tokens back (5).
3. **LiveKit learns no names.** The identity in a room is the id of the `call_participants` row; no name, no metadata. The names come from our own server. So neither the logs of LiveKit nor the paths of the recorder hold a person's name.
4. **One person, one place in a room.** The same person gets the same identity again. A second device pushes the first one out: measured, the first gets `DUPLICATE_IDENTITY` at once. The page says "You moved this call to another device" and does not come back by itself (else the two devices push each other out for ever). The page asks before it takes over. spec/05 wants person plus device; two devices of one person would whistle, and one could listen unseen.
5. **What a token allows.** Every right is named, because LiveKit grants what is left out: this one room, `canPublish` false until "Start" (8), then camera and microphone only (an audio consult: microphone only), `canPublishData` false, `canUpdateOwnMetadata` false, `canSubscribe` false until the gate is open (8). It is signed by a small class of our own (HS256, `Support/CallToken`); there is no official PHP library, and the community one (agence104, 1.3.5) brings more than we need. Life: `calls.token_minutes` (10). That limits the first entry only: LiveKit gives everybody who is connected fresh tokens.
    - **Taken out means out.** `token_revocation` is switched on in our LiveKit file (new in 1.14.0, off by default) and kept for 30 minutes. LiveKit forgets the removal after that, so no token may live longer: the largest value of `calls.token_minutes` goes from 60 to 20 (catalogue line 522), and `RemovedTest` compares the two. We remove a person with `revoke_token_ts` = now. **Without that time a token younger than one minute stays good:** measured, one of 17 seconds was still let in after the removal. With it our own token and those LiveKit had given were all refused, and a new one from our server let the person in. For this our tokens say `nbf` = the second they were made.
    - **Every change of rights takes back the tokens that are older than one minute,** the opening of the gate too; here LiveKit offers no time of our own. So a phone that has no line at that moment comes back in one of two ways, both measured. With an older token it is refused and put out without a reason, and LiveKit's library does not try again. The page then asks our server for a new token at once (it does so after every end that is not "removed", "other device" or "call over"): back in 2.7 seconds, with new tracks. **With a younger token, after 40 seconds away, it is let in with its OLD rights: it sends and hears nothing.** So `participant_joined` and every look compare the rights with what the gate says and set them again (10); measured, it heard at once. After 7 seconds away both kept their place and nothing was missing.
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
   - Asked again: at every token, and whenever a link, a login or a right changes (listeners on the events of WP-08 and WP-11). Whoever lost the right is removed at once, and no token they hold lets them in again (5).
   - An invitation: six digits, `calls.invite_code.expiry_minutes` (30), stored as SHA-256 with the id of the invitation, five wrong tries and it is dead, the same answer for "wrong" and "unknown". It is sent to the account with exactly this phone number; the page never says whether that number has an account (as WP-08 does it).
7. **Consent before the door.** With a consent row: token. Without one: only when a caregiver, a health worker or an acting adult booked, then the call waits for the voice (24). Every other case: 422 `consent_required`, with the tick on the same page.
8. **Nobody hears anybody before we say so: the gate.** Everybody enters without any right: may not send, may not hear. So whoever waits alone sends nothing, and there is nothing that could be recorded. The page tests camera, microphone and the way to the call server, all without sending.
   - **"Start":** the doctor has pressed it and the patient's side is in the room. Our server gives both the right to send, the pages send, the recordings begin (22).
   - **`OpenGate`** runs when the child rule holds, consent is there, and **the recorder has written "started" for every sound track** (or the mode is `off`). Then one call per person to LiveKit opens hearing and seeing, the consult goes to `in_progress`, the booking to `in_call`; `started_at` is set at the first gate only, the database lets it change never again. This is how "start to end" (FR-CALL-09) is kept.
   - Measured exactly this way with two browsers: from the right to send until both tracks were out 0.21 and 0.26 seconds; four recordings answered within 0.6 seconds; 12 seconds with the gate shut, and neither browser got a track; after the opening the picture was there in 0.12 and 0.16 seconds.
   - **A new track inside an open gate** (a phone changed its network, the camera is switched on, a guest comes): the pages do not take new tracks by themselves (`autoSubscribe: false`); they take a track when our server says it is being recorded. The browser tells our server the moment it has published (`/call/published`), because a notice can come 27 seconds late. It waits at most `recordings.track_wait_seconds` (3); then the track is heard anyway, the page says "Recording starts again", and the hole goes to `gap_ms`. A page that was changed could hear those seconds earlier; it hears nothing it may not hear.
   - **16a has no recorder, so two locks stand at the token route, and at "Start", "ring" and "call again", or a phone rings for a call that cannot be; they are those of plan-WP-12 decision 23:** `APP_ENV` is local or testing AND sample mode is on. Otherwise 503. The gate opens there with the reason `practice`, never with `mode_off`: that word belongs to a rule somebody made. 16b takes the lock away in the pull request that brings the recorder.

### What the server believes (16a)

9. **A notice from LiveKit is a doorbell, not a fact.** The route `POST /webhooks/livekit` checks the signature (JWT of our key, and the SHA-256 of the body as it came), refuses a token older than 5 minutes **and every token without the `sha256` claim** (a patient's own token is signed with the same key), writes nothing, starts one job for this room, and answers 200. The job **asks LiveKit** who is there and which recordings run, and writes that under a lock on the `call_sessions` row. It also compares everybody's rights with the gate and sets them again where they differ (5). So a notice that comes twice, late, in the wrong order or never changes nothing. LiveKit's own page promises no delivery. Measured: a notice answered with 500 comes again with the same id after 1, 2, 4 and 8 seconds, and all later ones wait behind it. After the fifth try a notice is given up for good (measured with an outage of 150 seconds), and the ones behind it come late.
10. **It also asks by itself:** `LookAtRoomsJob` every 15 seconds for each open room. The exact time of joining and leaving is taken from the notice when it fits what the look saw. The look is the truth, the notice is the speed. The job also asks when no room is open. Each good look compares itself with the good look before; more than 60 seconds between them is written to `call_look_gaps`.
    - **It has a queue of its own, NEW `calls`,** with its own supervisor (`supervisor-calls`, 4 workers in production, 1 on a PC, the number stands in the config; 30 seconds a job at most). There run `LookAtRoomJob`, `LookAtRoomsJob`, `RingJob` and `DecideOverdueJob`, nothing else. The reason stands in 11: a look that comes more than 60 seconds late turns every no-show of that time into `unknown`, and the office has to decide each one by hand. On `default` one long line of mails or a big import would be enough for that.
    - **After a new start of LiveKit its list of people is not true.** Measured: a patient whose browser had died with the server still stood there as `ACTIVE` after two minutes. So the look also reads when LiveKit was started (`process_start_time_seconds` on its metrics port, inside our network only) and keeps it in the row of that server (`call_look_state.node`). Whoever joined before the start of the server on which the room lies counts as gone until LiveKit names a new joining.
11. **`CallPresence` for WP-12** is asked with the moment it counts from: the start of a booked consult, `assigned_at` for "a doctor now". It answers doctor, patient's side, both or nobody, with the first and the last time. "There" means in the room, **seen by at least one look at or after that moment.** Who came early and left before was not there; who left during the grace time was. **The patient's side** is the patient, or the family manager or caregiver who has the right to consult for them. An invited guest alone never counts.
    - **The answer is `unknown`** when one of these is true. Then no money moves, nobody gets a mark, and the office decides:
      - a hole of more than 60 seconds between two good looks lies inside the judged time, whoever stood still, LiveKit or we;
      - the last good look is older than 60 seconds;
      - that side asked for a token or sent "tried" inside the time and was never seen (no microphone, no network);
      - the door was shut at any moment of the judged time (`calls.enabled` off, or the lock of 16a). Then it is `unknown` for both sides. The look writes this too.
    - **Added 30 Dec 2026 (decided by main): the call before runs late.** A doctor who is still in the call with the patient before is held up and not missing. For a **booked** time the answer is `unknown` as long as this doctor is in the call of another consult that really runs: its gate has opened, the consult is `in_progress`, and a fresh look has seen the doctor connected. A token, an empty room or a room whose patient is gone (`interrupted`) does not count, so nobody holds a booking by opening a room. When that call ends, the doctor has their own grace (`noshow.doctor_grace_minutes` of this booking, 5) to come over. **All of it ends at start + grace of the doctor + NEW `noshow.doctor_busy_extra_minutes`** (15, 0 to 30, effect now, class money): from then on `doctor missing`, as without this rule. 0 switches it off. Examples with 5 and 15: still talking at minute 6 = unknown; the other call ends at minute 8 = missing from minute 13; still talking at minute 20 = missing.
      - Meanwhile the patient reads one sentence: "The doctor is a little late and will come." Nothing speaks of another patient (`waitsFor` = `doctor_late`, never on the page of the doctor).
      - Not for "a doctor now": there nothing is counted against anybody, and the line gives the patient to the next doctor sooner.
      - The office hears of an `unknown` before the call only when nobody can be waiting any more: 30 minutes (the longest grace) + the new setting after the start.
    - **Added 30 Dec 2026: who is there is written under the lock of the booking** as long as the call has not begun: seen by a look, asked for a token, "I could not get in" (`ConsultRows::lockForPresence`). The no-show of WP-12 judges under the same lock, so either the no-show stands and no call opens, or the doctor was seen and there is no no-show (race C13).
    - **Who waits for the office stands on a list,** `/admin/consults/waiting`, the oldest first: presence `unknown`, row 2 of "Every end", and every consult that ended without an outcome. The office gets a notice at once. The health page shows how many and how old the oldest is, red after `calls.office_answer_hours` (24).
12. **Seconds of picture** (spec RT-32, WP-17 needs them for some medicines) are counted from what the server sees every 15 seconds: the doctor's and the patient's picture are both sent and not switched off. Numbers a browser sends are never used for it. They land in `consults.video_seconds` at the end.

### The page (16a)

13. **Which browsers.** Android Chrome, iPhone Safari (the newest three main versions), desktop Chrome, Edge, Firefox. Inside Facebook, Messenger or Instagram the camera may not work (step 0 looks): the page recognises them and shows "Open in Chrome" or "Open in Safari" with a copy button. The headers: `Permissions-Policy: camera=(self), microphone=(self)` and `connect-src` for the call server on the call pages only; everywhere else both are switched off.
    - The sound of the others may start only in a tap (LiveKit's README, and stricter on the iPhone): the button "Join" is that tap.
    - The screen stays awake while the call runs (`WakeLock`, where the browser has it).
    - Our own picture is switched off by the phone when the page goes to the background. The other side reads "camera paused".
14. **How the picture is sent.** H.264, one size, at most `calls.video_lines` (540) and `calls.video_kbps` (900), 24 pictures a second, **"keep the size, drop pictures"** (`maintain-resolution`), no second small version (`simulcast: false`). A phone that cannot send H.264 sends VP8; the recorder writes that as it comes too, as `.webm` (measured), and only the copy for watching is made new. Reason for one size: the recorder writes the picture as it comes; when its size changes in the middle, old players stop. A small version would help only a third person on a bad line. Sound: Opus with 32 kbps (NFR-04), with the doubled packets LiveKit switches on by default against losses.
    - A phone that is turned round changes the size after all. How the recording and the player take that must be seen on real phones ("What only two real phones can show").
15. **Weak network: the sound wins, in both directions.** Way down: LiveKit pauses pictures by itself when the listener's line is too small (`rtc.congestion_control.allow_pause: true`; without a line in our file it is off). The page helps: when its own numbers show a weak download for 3 seconds, it switches off the RECEIVED picture. Way up: weak for 8 seconds, its own picture goes off. A bar says "Weak network, sound only". "Good" for 20 seconds: the page offers the picture, it does not switch it on by itself. The test has a number: 200 kbps down, and from the fifth second on at least 95 of 100 sound packets arrive.
16. **A break.** The page tries for `calls.reconnect_seconds` (20) by itself; the library's own pauses fit (0, 0.3, 1.2, 2.7, 4.8 seconds, then 7). A row in `call_drops` is written when our look finds the person gone, not by the browser. LiveKit itself needs 21 to 29 seconds to see that a browser died without a goodbye (measured); the 20 seconds count from when it was last heard, not once more on top. After the opening of the gate every such end leads to the question of decision 17.
    - Patient gone: the doctor sees "The patient is gone", with "Call again" and "End".
    - Doctor gone: the patient sees "The connection to the doctor broke. We hold your time until 18:45" (`booking.doctor_drop_hold_minutes`, 15).
    - The consult is `interrupted` from the 20th second on, and `in_progress` again when both are back.
    - A call-back opens a new room (2) and rings (17). After three calls without an answer the page tells the doctor to end.
17. **"Did the patient get enough?"** The doctor is asked after every end but one: the doctor's own "End" in a running call, when both were together for at least `calls.enough_minutes` (5). A shorter call that the doctor ends asks the same question in the same dialog. Yes: the consult goes to `ended`. No, with one sentence: "call again" as long as the clock runs, or money back through WP-13's one door, `RefundDoor::owe(booking, refunds.not_enough_service_bp, 'call_not_enough')`, in the same transaction.
    - **"Together"** is counted by our looks and is the sum over all rooms of the consult: 4 minutes, a break and 4 more are 8.
    - **The clock** (`decide_until`) runs for `booking.doctor_drop_hold_minutes` (15) from every such end. "Call again" answers the old question and opens a new room **with a clock of its own from its first second.** The consult stays `interrupted` until both are in it and its gate is open.
    - **Our own hole does not count.** `DecideOverdueJob` looks every minute, but judges only after a good look. A hole (`silent`) inside a running clock moves `decide_until` by its length.
    - **No answer when it has run out.** Together for 5 minutes or more: the consult counts as held. Less: the office decides and the money waits. **The office also decides, however long the call was,** when the doctor went and did not come back, when both never came back after a stand-still of our call server, and when the patient took the consent back.
    - **The doctor answers too late:** the answer is kept as a statement (`doctor_statement`) and stands beside the case on the office's list. The office still decides.
18. **The end.** The doctor can always end the call, whatever is still open (RT-24). After `calls.max_minutes` (120) the system ends the room, with a word 5 minutes before. **An empty room has two clocks at LiveKit,** and our server sets both to `calls.room_empty_seconds` (300) when it makes the room: `empty_timeout` counts until somebody comes, `departure_timeout` after everybody has left. The second is 20 seconds if nobody sets it; the room would be gone before we looked. **At the end our server deletes the room and looks again** that it is gone; a room it could not delete is tried every 15 seconds and is red on the health page.
    - What an end does to consult, booking, seat and money stands in ONE table, "Every end". Also written then: `video_seconds`, `quality_summary`, the event `ConsultCallEnded`.
    - **The call page counts as use.** While a person is in a room, its question `/call/state` keeps the login alive, for the patient and for the doctor (`IdleTimeout` gets this one exception). Else a doctor is signed out after 30 minutes and cannot answer 17.
    - The three points of the checklist are ticked during the call or after it. The third exists only for a child. WP-17 asks for them when it closes.
19. **Chat and papers.** A line goes to our server, is stored sealed, and is then announced on the channel with its id only. Never through LiveKit's data channel, so it is saved, can be exported, and is not lost in a break. A paper goes through `FileStore` (type, size, picture made smaller) into the vault of the patient, marked with the consult; what the patient hid stays hidden. The doctor sends papers the same way. Both work 30 minutes before the call and until the consult is closed.
20. **Numbers about quality.** The page sends one row per minute (kbps, lost packets, delay, quality word); at most 3 minutes back, only for the own place. They serve the office and us, never a decision about money. `quality_summary`: middle, worst minute, breaks, seconds with sound only.

### Recording (16b)

21. **LiveKit and the recorder get a Valkey and a network of their own.** The recorder needs the Valkey of LiveKit; today that is the one with our queue and our sessions. Whoever took the recorder over could put a made-up job into the queue. So: NEW service `livekit-valkey`, NEW network `calls` with LiveKit, its Valkey, the recorder and the store; the recorder is in no other. It reaches neither the app's Valkey nor PostgreSQL nor the app; a test asks from inside the recorder. The app's Valkey gets a password on every real server (WP-25).
    **Each track is recorded for itself, without cutting it anew** (Egress `StartEgress`, preset `PASSTHROUGH`; Opus without cutting anew since 1.16.0). Sound as `.ogg`, picture as `.mp4`, or `.webm` for VP8. Both in one file is refused (400). Automatic room recording is not used: it cannot wait for a consent and cannot leave out the picture. Egress 1.16.0 is one day old: we read its open issues again before 16b.
22. **Our server starts every recording itself,** for each track that appears after "Start" with consent there, never before; first the row `asked`, then the call to Egress, then its id. When the answer is lost, the look (10) finds the running recording by its path, which holds the id of our row. So none is forgotten, and one that runs twice is stopped.
23. **In pieces of `recordings.piece_minutes` (5).** Egress writes a recording to its own disk and sends it only at the end. **When it was killed in our test, nothing at all was left.** So our server starts a new recording of the same track every 5 minutes and stops the old one when the new one runs (tried with 5 seconds of overlap). At most 5 minutes can be lost, files in clear are small and are locked soon, and no single job gets big. The smaller pieces that Egress could make itself (HLS) are refused for `PASSTHROUGH`.
    - `recording_tracks` holds one row per piece: `piece_no`, UNIQUE (`call_participant_id`, `kind`, `piece_no`).
    - **The seam needs no clock.** Old and new piece hold the same packets, byte for byte. The join looks for the beginning of the new piece in the old one (a key picture; 50 sound packets in a row) and drops what is there twice. Sound is glued this way; it is the clock of the film. Each picture piece is then put at its own place, the difference of Egress's `started_at`, so small errors do not add up.
    - **`started_at` is true to 13 to 69 ms, but not for the first recordings of a newly started recorder.** Measured with four of them: the sound lies half a second wrong (0.47 and 0.56) through the whole piece, the picture only in its first 7 seconds. **Tried on 30 Dec against Egress 1.16.0:** the recorder reads the list of its media parts at the first recording, and that takes the second. `gst-inspect-1.0` once before it starts does the same without a recording: worst error 0.069 seconds in four new recorders (0.045 to 0.064 for the sound, 0.050 to 0.069 for the picture) against 2.59 and 1.20 without it. So it stands in the start command, and the recorder reports for work only afterwards; no recording of nothing is needed (0.118 with one). **And the join checks it:** at the first seam the packets say how long the first sound piece really is; its beginning is counted back from the start of the second one. Tried on these bad pieces: from the seventh second on at most 16 ms apart instead of 550. "End minus the length of the file", our first idea, is dropped (33 to 128 ms wrong with a warm recorder).
    - The first piece of each track has a random length between half and whole, so the changes of a full hour do not fall together.
    - **Does a recording run?** Only when both say so: `ListEgress`, which calls a dead recorder `ACTIVE` for good, and its place in the room (gone 20 seconds after its death, but still there after a new start of LiveKit). Else new recordings are started at once and the hole is written down.
    - **`EGRESS_FAILED` does not mean "no file".** When LiveKit was killed, every recording ended by itself; two of four were called failed, and all four files held everything up to the kill. We judge the file, not the word.
    - A release never stops the recorder hard: asked to stop, it finishes its running recordings first (measured). The new one is started before the old one goes.
24. **Consent by voice** (RL-16 d, FL-09 5b to 5d). The gate opens for the talk, the consult stays `waiting`, nothing is recorded, the AI is off. **This talk has a clock too:** `calls.consent_talk_minutes` (5) from the opening of the gate to "Patient agreed", with a word one minute before. The doctor presses "Patient agreed": the recorder starts, a clock of `calls.spoken_consent_seconds` (120) runs. The doctor asks once more on the recording and presses "Confirmed": `RecordConsent` writes `doctor_verbal` with the place in the recording; then `in_progress`. **The giver is the login of the patient, or of the family manager** (the class takes no other); the doctor who heard it stands in `heard_by_doctor_id`. Who has neither a login nor a manager cannot consent by voice: a signed paper first, taken in by WP-24, and it is on the lawyer's list.
    - No, or one of the two clocks runs out, or somebody goes and is not back when it does, or the doctor ends: the recorder stops, the files are deleted (also the clear ones, and the job looks that they are gone), the call ends with `consent_refused`, consult `cancelled`, booking `cancelled` with everything owed back. The database has no way from `in_progress` to `cancelled`, which is why the consult waits.
    - **"I take my consent back" in the running call:** the doctor or the patient's side presses it, the recorder stops, the call ends (`consent_withdrawn`) and cannot be called again. The consult has begun, so it cannot be `cancelled`; it goes the way of row 13. The recorded part stays locked until the lawyer has answered (list, 7).
    - In the mode `off` the database still wants the place in the recording. So only the sound of the consent is recorded and kept (`keep_from_ms`), and the recorder stops at "Confirmed".
25. **Is there room, for the recorder and on the disk?** Asked before the doctor's "Start".
    - **The recorder at the full hour.** Egress takes new work up to 80 percent of its processors and holds the cost we configure for 15 seconds. Eight calls that begin together are 32 starts. With 3 processors and a cost of 0.15 only 16 fit, the rest wait. So the cost is what we measured, 0.07 (2.4 / 0.07 = 34), sound tracks are asked before pictures, because the gate waits for sound only, and the change of pieces is spread (23). The test: 32 starts in 20 rooms.
    - **The disk:** NEW setting `recordings.min_free_gb` (25), below the floor of films (`videos.min_free_gb`, 50; a check between settings keeps it so). So films stop first, then recordings; prescriptions never ask. Can the free room not be read, the last good number counts for an hour; then the health page is red and Question 2 decides.
26. **The recorder fails.** What the two see and what happens is Question 2. Technically both ways exist: `gate_reason = 'without_recorder'` and a row `not_recorded` with the reason, or a wait. In the middle of a call: it is tried again at once and then every 15 seconds; "Recording starts again" on both pages; the missing time goes to `gap_ms` and the recording becomes `partial`; the office gets a line, never silence.
    - **They hear it too** (spec/03 line 594, "sees and hears"): at "Start" the doctor's page shows the sentence to say aloud, "This call is recorded", and both pages show it as long as the call runs.

### Where the recordings lie (16b)

27. **The storage does not lock our recordings. We do it ourselves.** Garage answers "Unimplemented action" (501) to both `GetBucketEncryption` and `PutBucketEncryption`; it even takes a file **with** the request to lock it (`x-amz-server-side-encryption: AES256`), says 200 and locks nothing ("Measured"). Egress cannot send a key of its own with a file. So today's comment in `Bucket.php` (lines 26 to 29) describes a protection that does not exist.
    - The recorder gets its own key that can **only write**, into a new bucket `intake`. Measured: that is enough for it. A stolen recorder key reads nothing.
    - **The work on recordings has a queue of its own, NEW `recordings`,** with a connection (`redis-recordings`, which waits 660 seconds) and a supervisor (`supervisor-recordings`, 600 seconds a job at most). `SealTrackJob`, `BringBackupInJob` and `ComposeReplayJob` run there, not on `media`: that queue has one worker, and one health film may hold it for 900 seconds (plan-WP-23). In that time every recording would lie in clear, and a patient who wants to watch would wait. How many workers it has is a number in the configuration of each server (`RECORDINGS_WORKERS`, 2 at the start), so one more machine only needs its number. With about 75 calls at the same moment one piece comes every second (75 calls, 4 tracks, 5 minutes a piece; counted, not measured).
    - `SealTrackJob` (queue `recordings`) takes each finished track, counts its SHA-256, checks the kind and the length against what Egress said, seals it (28), stores it in `recordings`, reads it back once, then deletes the clear file. Then the row says `complete`.
    - A clear file older than 15 minutes is red on the health page. When the store does not answer, Egress writes to its own folder (`backup`, measured: after 8 seconds, and it says so in the notice); that folder lies on a volume of the recorder's machine. **A small sender stands beside each recorder** (`infra/recorder/send-backup.sh`, a container of its own in the network `calls`): every minute it puts what lies there into `intake`, under the same name, and deletes the file only after the store has said yes. It has the recorder's key, which can only write, and nothing else. A job of ours could not do this, because the recorder stands on another machine than the app in the real operation, and there it cannot see the folder. `BringBackupInJob` then looks into `intake` every minute, finds the track by the name of the file and starts `SealTrackJob`. A track whose file has not come after 15 minutes is red on the health page.
    - **A clear file is deleted unsealed only when it is proven to be no film.** `SealPiece` tries every file of a piece, the largest first. A file larger than the sealed one, at once or later, is sealed in its place: the old one and the copies made of it are deleted. Beside a sealed piece a file of the same size or smaller is deleted. A larger one that is no film waits like every refused file, and one of a recording that was deleted or shut goes unsealed. While something lies in clear, `clear_deleted_at` is empty. A file is given up only after it has lain in `intake` for 7 days AND was itself refused at least twice over at least 24 hours (`refused_files` on the piece: name, time of writing, size, count, since when). A new file under an old name begins at zero. While sealing itself is out of order nothing is deleted, the health page is red and somebody is called once a day.
    - **Deleted is not gone at once:** Garage keeps the blocks of a deleted file for at least 10 minutes and then frees them without writing over them. "Deleted" in this plan means: no name and no key leads to it. What is left is the reason for the next line.
    - The disk of the server is encrypted as a whole as well: a clear file lies there for minutes. That belongs to the deploy (WP-25) and is a hard condition before real patients.
    - **Not only recordings:** `ClinicalDocs`, `Staging`, `ReplayCache`, `Backups` and `HealthVideos` stand in the same line 35. WP-16 changes `Recordings` and `ReplayCache`, and 16a already corrects the false comment. The others: CR-16-02.
    - **Each bucket names its own store.** Today one line, `core.files.disk`, holds for all nine. NEW `core.files.disks`: one line for each bucket (also `intake`), all `s3` today, so nothing changes; `FileStore` asks for the store of this bucket. So the recordings, which fill the disk, can move to a storage company alone, and the prescriptions stay. How to move, without a pause: copy everything; copy what came since; change the line; copy the rest once more; look for each file by its hash; only then delete the old ones. That works because a stored file never changes. What is deleted during the move is deleted in both places. The files are sealed by us before they leave (28). Before anything goes to a company outside the country, the lawyer is asked.
28. **Sealed in pieces.** NEW `Core\Files\PieceCipher`, `Encryption::Pieces`: every MB is sealed for itself (XChaCha20-Poly1305, random nonce) and bound to the file's id, its number and the count of all, so no piece can be exchanged, moved or left out. The key of the file is wrapped by the app key, as with an envelope. Playing opens only the pieces it needs, through the same `playLink` and `play` as health videos; `isStreamOnly()` takes in `ReplayCache`. HLS is not used (plan-WP-10 decision 24a).
29. **How long.** `retention_until` = end of the call plus `retention.recordings.years` (5); `video_retention_until` plus `retention.recordings_video.years`: Question 1. `DeleteOldRecordingsJob`, every night: asks `LegalHolds`, an open complaint, incident or request first; deletes the files, keeps the rows (that there was a recording, who watched). The picture can go earlier than the sound.

### Watching (16b)

30. **For watching, one film per person is put together:** picture unchanged, sound as AAC (to our knowledge older iPhones do not play Opus in OGG; step 0 looks). The two films stand side by side with one play button; the sound of the doctor is the clock, the other follows. Measured: 93 seconds out of three pieces, sound made new, ready in 2.7 to 3.6 seconds with two processors. 15 minutes are therefore about half a minute, counted and not tried.
31. **It is made when somebody asks,** not for every call, because few are ever watched. The page says "We prepare your recording". The copy is sealed like the original, serves everybody who may watch, and is deleted `recordings.copy_hours` (24) after it was last played. The tracks stay the truth.
32. **The kitchen for it is the locked container of plan-WP-23** (decisions 5 to 7 there), because a stranger's browser made these pictures. An own instance with own folders, so a long health video never holds up a patient. **WP-23a builds the container and the class that talks to it;** 16b adds its own script and folders. If 16b should come first, it builds the container after plan-WP-23 decisions 5 and 6. The folders of 16b lie in memory, not on a disk: PHP opens the seal and lays the film there in clear. They are emptied at every start and when they are older than 15 minutes, with a line on the health page.
33. **Who may watch** is one class, `Support/MayWatch`; its answer is one of five words of basis or no. It is asked at the page, at the address, and for every MB:

| Who | When | What | Reason |
|---|---|---|---|
| Patient; managing adults of a dependant; the grown child alone after the move to an own account | until `patient_replay_until` | picture and sound | none; PIN again (`step-up`), not within 24 hours after a PIN reset |
| Caregiver | only with the scope `recordings`, which exists only while `caregiver.may_share_recordings` is on (today off) | as the patient | none |
| Doctor of the consult | as long as it exists | picture and sound | none; two-step again |
| Medical lead, admin | the consult is in a quality sample handed to them, or a complaint they handle, an incident (`RecordingBasis`) | picture and sound | 10 letters or more |
| Operations | a complaint they handle, or delivering a request | sound only | the same |
| Supervisor | a complaint they handle, an incident in the own shift | sound only | the same |
| Everybody else | never | 404 | |

    - "Sound only" is another file, not a hidden picture: the copy of kind `sound` never held one.
    - Nobody watches their own case as staff (`NotSelf`).
34. **A stream, no download.** 1 MB at a time, `no-store`, only from our own page, the address dies with the session. For staff the page writes the viewer's name and the time across the picture. **Said plainly:** nobody can stop a person from filming the screen.
35. **Every view leaves a line** before the first MB: who, role, why, which case, from when; the end is written when the page closes or after 5 minutes of silence. The patient sees in "Who opened my record" that staff watched, with the role and the kind of reason.
36. **After 7 days: a request** (FR-ADM-05). The patient writes why. Medical lead or admin approves, operations deliver. Who asks, who approves and who delivers are three people (`delivered_by`, checked by the database too); neither of the last two is the doctor of the consult, stands on the patient's side or was in the call, with any login of the same phone number (`OwnConsults`); both give their PIN again. A row of the own side shows no name and no word: the patient gets a new window of `recordings.request_days` (3) on the same page. The spec's second way, "secure copy", is not built: a file that leaves us cannot be taken back. Closed by itself at the end of the window.
37. **Recording rules** (CR-10). Page for admin and medical lead: by speciality, by kind of consult, or both; mode; a reason; who and when. No row = picture and sound. It counts for consults that are opened afterwards; `RecordingModeFor` asks again when the call starts, and the stricter of the two counts.

### Quality review (16b)

38. **The sample.** Every night, from the consults that ended the day before with a recording: `quality.sample_bp` (500 = 5 of 100), at least one when there was any, drawn by the server's random numbers, evenly over the doctors. Handed out in turn to active medical leads, never to one of its own sides (`OwnConsults`: doctor, patient's side, in the call). A lead who comes to a side later cannot finish it: it goes to another one, and with nobody left it waits without a name, is counted on the page and is asked again every night. If there is no medical lead, the sample waits and the page says so.
    - The page: the film, the list `quality.review_criteria` with "no, partly, yes" each, a remark (sealed). Points = share of what could be reached, 0 to 100. The list is stored with the review.
    - The doctor sees the own points and remarks, without the name of the reviewer. Nothing happens to a doctor by itself.
39. **Sizes are watched.** The health page shows: how old the oldest job on `calls` and on `recordings` is, free room **and in how many days the disk is full** at the pace of the last week, clear files in `intake` and in the cutter's folders, what waits for the office and since when (11), tracks that did not end, recorder full, gaps per 100 calls.

### Network (16a prepares, the deploy opens)

40. **Way in, in this order:** UDP on one port (7882), then TCP (7881), then TURN with TLS on 5349, TURN/UDP on 3478 (docs.livekit.io, "Ports and firewall"). Mobile networks often put many people behind one address. Which way works in Bangladesh nobody has measured yet: list for two phones, point 1. LiveKit's own TURN is used, no second program. It needs an own name (`turn.`) and a certificate.
    - **On the real server TURN with TLS answers on 443,** as spec/01 lines 121 and 387 promise, because some networks let only 443 through. One address is enough: a program in front reads the name (SNI) and sends `turn.` to LiveKit and the rest to the website. LiveKit's guide "Virtual machine" does it so. That is WP-25; 5349 is for our own machines. It is tried with "TURN only", everything else shut, before the first patient.
41. **The page's address and ours differ.** Phones go to `wss://calls.<our name>`, PHP to `http://livekit:7880` inside. Two settings of the environment, `LIVEKIT_PUBLIC_URL` and `LIVEKIT_URL`.
42. **New settings:** `calls.enabled` (**no** until 16b, the sample data of practice machines switch it on; later the door of "Rollback"), `calls.enough_minutes` 5 (1 to 30), `calls.office_answer_hours` 24 (1 to 72), `calls.consent_talk_minutes` 5 (2 to 15), `recordings.track_wait_seconds` 3 (1 to 10), `recordings.min_free_gb` 25 (5 to 500), `calls.open_before_minutes` 10 (0 to 60), `calls.max_people` 6 (2 to 10), `calls.video_lines` 540 (360 or 540 or 720), `calls.video_kbps` 900 (300 to 2500), `calls.reconnect_seconds` 20 (10 to 60), `calls.spoken_consent_seconds` 120 (60 to 300), `calls.max_minutes` 120 (30 to 240), `recordings.copy_hours` 24 (1 to 168), `recordings.request_days` 3 (1 to 14), `recordings.piece_minutes` 5 (2 to 15), `recordings.wait_seconds` 30 (10 to 120, Question 2). The words, the 15 seconds of the look and the 60 seconds of "unknown" are fixed in code: no-shows depend on them.

## States

**The try to call** (`call_sessions`, moved only under a lock on its row):

| From | To | Who moves it | What follows |
|---|---|---|---|
| none | open | the first person who asks for a token, not earlier than 10 minutes before; a call-back; a duty doctor's "yes" | room at LiveKit |
| open | gate open | `OpenGate` (8), or "Patient agreed" (24, without the consult moving) | hearing on |
| open, gate open | ended | one of the ends below | as the table says; `decide_until` when a question is open |
| ended | closed | the look has seen that the room is gone there | none |

**Every end.** Divided by the state of the consult, because that is what the database asks (`consults_guard`, `2026_12_13_000600` lines 122 to 131). It knows these steps and no other: `waiting` > `in_progress`, `cancelled`; `in_progress` > `interrupted`, `ended`; `interrupted` > `in_progress`, `ended`. The column "Step" names what it sees. A seat exists only for "a doctor now" and is freed through `PatientLine::end()`, the one name for it.

| # | What happens | Step | Booking | Seat | Money | WP-17 |
|---|---|---|---|---|---|---|
| | **The consult is `waiting`** | | | | | |
| 1 | One side or both were never in after the start | none; then WP-12's no-show rule: `waiting` > `cancelled` | `no_show_*` | the same rule | as plan-WP-12 decision 29. `unknown`: no step, the office's list, nothing moves | nothing |
| 2 | The patient's side was in and went first, while the doctor was there; or the patient's side was in and the gate could not open because of it (no adult, no consent), and the doctor ends | none until the office has said "did not come" or "all back"; then `waiting` > `cancelled` | stays; then as the office says | free at once | waits for the office | nothing |
| 3 | The patient's side was in, and the doctor went first or pressed "End" before the gate opened (`before_gate`), and is not back after `noshow.doctor_grace_minutes` (5) | booked: `waiting` > `cancelled`. A doctor now: no step, the consult loses its doctor | `no_show_doctor`, with the mark; a doctor now: `in_queue`, first place (`backInLine`) | `away` | all back, `doctor_no_show`; in the line nothing moves | nothing |
| 4 | Both went, no look can say who was first, and neither is back after 15 minutes; or the gate never opened in 120 minutes | `waiting` > `cancelled` | `cancelled` | free | all back, `call_not_started` | nothing |
| 4b | The doctor was given the care of the patient after the payment, and the call has not begun (30 Dec 2026, plan-WP-12 decision 50). Asked at every place, at "Start" and at the gate; a call that has begun once is never asked again | `waiting` > `cancelled` | `cancelled` | free | all back, `call_not_started` | nothing |
| 5 | Consent by voice: "no", or one of its two clocks, or an end or a break that lasts until the clock runs out (`consent_refused`) | `waiting` > `cancelled` | `cancelled` | free | all back, `consent_refused` | nothing |
| 6 | Our call server stands still or starts anew | none; the same room goes on | stays | kept | the hole makes 1 to 4 `unknown` | nothing |
| | **The consult is `in_progress`** | | | | | |
| 7 | The doctor ends (`normal`), or 120 minutes are over (`time_limit`), together for 5 minutes or more | `in_progress` > `ended`, outcome `enough` | `completed` | free | released by the rule of WP-13, from `ended_at` | begins |
| 8 | The same, together for less | `in_progress` > `interrupted`, clock, the question | `in_call` | kept | waits | waits |
| 9 | The patient's side is gone for 20 seconds (`patient_dropped`) | the same | `in_call` | kept | waits | waits |
| 10 | The doctor is gone for 20 seconds (`doctor_dropped`); the patient is told how long we hold | the same | `in_call` | kept | waits | waits |
| 11 | Both are gone. Who went first decides between 9 and 10; **if no look and no notice can say it, it was the doctor.** After 300 seconds the room closes (`timeout`) | the same | `in_call` | kept | waits | waits |
| 12 | Our call server stands still for more than 20 seconds | the same; the same room goes on when it is back | `in_call` | kept | waits | waits |
| 13 | Consent taken back in the call (`consent_withdrawn`) | the same, but no "call again" | `in_call` | kept | waits | waits |
| | **The consult is `interrupted`** | | | | | |
| 14 | Both are back in the same room | `interrupted` > `in_progress` | `in_call` | kept | waits | waits |
| 15 | "Call again" | none; a new room with a clock of its own. Both in and the gate open: `interrupted` > `in_progress` | `in_call` | kept | waits | waits |
| 16 | The doctor presses "End" | none; the question, the clock goes on | `in_call` | kept | waits | waits |
| 17 | "Yes, enough"; or no answer and together for 5 minutes or more. Not without an answer after 10, 13, or 12 when both never came back | `interrupted` > `ended`, outcome `enough` | `completed` | free | as 7 | begins |
| 18 | "No", money back | `interrupted` > `ended`, `not_enough` | `completed` | free | `RefundDoor`, `call_not_enough` | begins; `unable_to_complete` is possible |
| 19 | No answer in every other case | `interrupted` > `ended`, outcome empty | `completed` | free | **waits, on the office's list,** until the office says 17 or 18 | begins: a patient who was examined does not wait for the office |

After 15 without an answer rows 17 and 19 hold like after any other room.

**A new start of LiveKit is not an end.** Measured: the room lives on in its Valkey with the same id, and both browsers come back by themselves. `service_down` is written only when LiveKit answers, does not know the room, and our last good look had people in it (its Valkey was lost too); then both get a new room at once, and rows 6 and 12 hold. A room that is gone because everybody had left is row 11.

**The consult** besides: `waiting` > `in_progress` at the first gate or at "Confirmed"; `ended` > `closed` by WP-17.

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
| C7 | two jobs seal the same track, also the one after `BringBackupInJob` and one on another machine | one file |
| C8 | delete at the end of the time against a legal hold, a complaint, an incident, a request, a quality review | whoever needs it wins, or the file was gone before. A trigger on those four tables changes the row of the recording, the one the deletion locks |
| C9 | the clock of the open question against the doctor's "yes, enough", and against both coming back | one answer |
| C10 | the same person on two devices at once | one place |
| C11 | a call-back whose clock runs out against its gate opening | `in_progress`, or ended; never both |
| C12 | two of the office answer at once; the office answers while WP-17 closes the consult for the doctor, both orders | one answer, one debt; both lock person, booking, consult. A later "enough" takes no debt back (plan-WP-17 decision 24) |
| C13 | the doctor is seen, asks for a token or says "I could not get in" in the second in which the no-show is decided, both orders | the no-show stands and no call opens, or there is no no-show; never both |

## Threat model

| Danger | What could happen | What stops it | What is left |
|---|---|---|---|
| **A stranger in the room** (token passed on, guessed room, old token) | hears a consult | room names are random and new per try; the token names one place that belongs to one login; a second user of it pushes the first out and both see it; the gate; everybody is shown; who was taken out has no valid token any more (2 to 6) | whoever has the unlocked phone of the patient. The doctor asks for age and identity (checklist) |
| **Listening in from inside** (supervisor, admin, somebody with the LiveKit key) | silent monitoring | no role gets a token; hidden places only for the recorder, whose identity must be one of our recordings: the look removes every other hidden one and raises an alarm | whoever holds the key of the call server could enter hidden for up to 15 seconds, again and again. PHP and the recorder hold it: see the recorder's row |
| **A faked notice** | a call ends, a no-show is written | signature and body hash, a token without the hash is refused; and even a true one only starts a question to LiveKit (9) | none known |
| **A client that lies** (other name, camera called microphone, numbers) | false data | rights in the token; 1.14 checks the kind of a track; names from our server; numbers serve nothing that costs money | none known |
| **The call server is stopped by one packet** | all calls end | 1.14.1; `restart`; measured: both browsers are back in the same room 6 to 14 seconds after the server | the next hole of this kind; updates belong to the monthly routine (WP-25) |
| **Recordings are stolen** (disk, backup, bucket key) | the worst that can happen in this product | sealed by us, keys wrapped by the app key, which is not in the store; the recorder's key only writes; clear files live for minutes on an encrypted disk, in the cutter's folder in memory only | whoever has the server and the app key together; blocks of a deleted clear file for 10 minutes and more (27) |
| **Staff watch out of curiosity** | trust is gone | a case is needed, a reason, a line before the first MB, sound only for operations, name across the picture, the patient sees it, a monthly list for the medical lead | a person with a real case who watches more than needed |
| **A stolen phone of the patient** | recordings of the last 7 days | PIN again, not within 24 hours of a PIN reset, new devices ask for the PIN | PIN and phone together |
| **A film as a weapon** (a changed browser sends broken H.264) | the program that joins films is taken over | the locked container of WP-23: no network, no secret, own user, one film at a time | as written in plan-WP-23 |
| **The address of a film is passed on** | somebody else watches | signed for this file, asked again for every MB with the login of the page | none known |
| **The recorder is a new program that everybody feeds** | it is taken over by a broken picture | own container without rights; own network and own Valkey, so it reaches neither our queue and sessions nor the database nor the app (21); its key to the store only writes; monthly update | **it holds the secret of the call server, it cannot work without it.** Whoever takes it over can enter any room, listen and end calls, until the secret is changed; hidden strangers are thrown out by the look (10). It could also send wrong recordings. The recordings already sealed stay shut |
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
| POST P`/call/token` | the same | `call_token` | session if none is open, participant; `{url, token, place}`; 409 `too_early`, `call_over`, `other_device` (goes on with `take_over: true`), `room_full`; 422 `consent_required`, `adult_missing`; 503 `call_service_unavailable`, the time stays held, the try is written; 503 `practice_only` (16a, decision 8; the same at `start`, `ring`, `call-again`). A shut door is in `call_look_gaps`, so nobody is judged |
| GET P`/call/state` | the same | `api` | state, people, ring, held until; the page asks every 10 seconds, the channel is the fast way |
| POST P`/call/tried` | the same | `call_write` | "wanted to join and could not", with a word from a list; makes a no-show `unknown` (11) |
| POST P`/call/published` | a person of this call | `call_write` | starts one look at this room; the browser's word itself is not believed |
| POST P`/call/ring/answer`, `/decline` | patient's side | `call_write` | `call_rings` |
| POST P`/call/leave` | the actor in the call | `call_write` | removed there |
| POST, DELETE P`/call/invitations` | `calls.call.invite`; person or manager | `call_write` | invitation, audit |
| GET, POST `/app/calls/code` | signed in; code, tick of the call terms | `call_code` | `invitee_call` consent, participant |
| GET, POST P`/call/messages`; POST P`/call/papers`; GET `/app/calls/papers/{file}` (signed) | `calls.chat.use`, a person of this call | `call_write`; `upload`; `api` | line, vault item; access log |
| POST P`/call/numbers` | a person of this call | `call_numbers` | minute rows |

**16a, doctor and office**

| Route | Key and rule | Limiter | Writes and answers |
|---|---|---|---|
| GET `/console/consults/{consult}/call`, POST `.../token`, GET `.../state`, `messages`, `papers`, `numbers`, `published`, `leave` | as above, the doctor of this consult | as above | access log `consult` at the page |
| POST `.../start` | `MayEnter` as doctor; name shown to the patient for 5 seconds or more (WP-12 decision 39) | `call_write` | session, ring; gives both sides the right to send once both are in; 409 `consent_due`, `recorder_not_ready` (16b) |
| POST `.../ring` | the same; one ring at a time | `call_write` | ring, notice, SMS after 30 seconds |
| POST `.../end` | `calls.call.end`; always allowed | `call_write` | the end (18), audit |
| PUT `.../checklist` | `calls.checklist.fill` | `call_write` | one point |
| POST `.../enough` | the same; after an end that asks (17) | `call_write`, `Idempotency` | decision, consult, `RefundDoor`. After the clock: 200, kept as a statement; 409 `already_decided` when the office has answered |
| POST `.../call-again` | the same; as long as the time is held | `call_write` | new session with its clock, ring; 409 `consent_withdrawn` |
| GET `/admin/consults`, GET `/admin/consults/{consult}/call` | `calls.quality.read`; supervisor only the own shift | `api` | states, breaks, numbers, "tried", holes; no name of an illness |
| POST `/admin/consults/{consult}/enough` | `booking.no_shows.override` (as in WP-12 decision 42), a reason | `api`, `Idempotency` | the office answers row 19 of "Every end"; audit. Row 2 and `unknown` go through WP-12's route |
| GET `/admin/consults/waiting` | `booking.no_shows.override`: who answers sees the list | `api` | what waits for the office (11), since when, together for how long, what the doctor stated |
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

**Notices:** "your doctor is calling" (in-app at once, SMS after 30 seconds: ONE `notify()` call with `notBefore`, WP-15 keeps the two apart; the SMS goes out only while the doctor still waits), "the doctor is gone, we hold your time", "your recording is ready", "request approved, refused". No word about illness or speciality. The reminder "join soon", 10 minutes before, is sent by WP-15 (its decision 13), not by us.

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
| `infra/local/compose.yaml` (network `calls`, `livekit-valkey`, Egress, bucket, volume), `infra/local/livekit/*.yaml`, `infra/recorder/send-backup.sh` (27), `scripts/setup-local.ps1`, `config/{services,core,filesystems,horizon,queue}.php`, `.env.example` MODIFIED, `Core/Health/Checks/{CallServerCheck,RecorderCheck}.php` | lead |
| `Accounts/Actions/Consent/RecordConsent.php` (`heard_by_doctor_id`), `Foundation/Http/Middleware/IdleTimeout.php` (one exception, 18), `Core/Settings/Checks/RecordingFloorBelowVideoFloor.php`, `Support/PracticeLock.php` | lead |
| `settings-catalogue.php`, `permission-matrix.php` (no new key), `person-data-map.php`, `RateLimits.php`, `QueueName.php`, `routes/{console,channels}.php`, `NotificationTemplateSeeder`, `ConsentDocumentSeeder` (`invitee_call`, draft), words `lang/json/{call,call_errors,recording,quality}` file names, `calls-pages.d.ts` | lead, step 1 of each half |
| **A `room`** `Actions/Room/{AskToken,OpenGate,EndCall,Leave,TakeOver}.php`, `Jobs/{LookAtRoomJob,LookAtRoomsJob}.php`, `Http/Controllers/{TokenController,LiveKitHookController}.php`, `Support/CallTablePresence.php` (binds `CallPresence`) | A |
| **B `patient-page`** `resources/js/kit/call/{room,devices,people-strip,network-bar,ring,ended}.tsx` and their hooks, `pages/patient/calls/{call,code}.tsx`, `Http/Controllers/Patient/*`, words `call` | B |
| **C `doctor-page`** `pages/console/calls/{call,enough}.tsx`, `kit/call/{checklist,doctor-bar}.tsx`, `Actions/{Ring,Checklist,Enough,CallAgain}`, `Jobs/{RingJob,DecideOverdueJob}.php` (`RingJob` only ends rings, it sends no SMS), `Http/Controllers/Console/*` | C |
| **D `beside-the-call`** `Actions/{Chat,Papers,Invite,Numbers}/*`, `kit/call/{chat,papers,invite}.tsx`, `pages/admin/consults/*` | D |
| **E `recorder`** `Actions/Recording/{StartTrack,StopTracks,SpokenConsent,DeletePart}.php`, `Jobs/{SealTrackJob,BringBackupInJob,DeleteOldRecordingsJob}.php`, `kit/call/spoken-consent.tsx` | E (16b) |
| **F `watching`** `Actions/Watching/*`, `Jobs/{ComposeReplayJob,ClearReplaysJob}.php`, `kit/call/two-films.tsx`, `pages/patient/recordings/*`, `pages/console/recordings/show.tsx`, requests | F (16b) |
| **G `quality-and-rules`** `Actions/Quality/*`, `Jobs/DrawSampleJob.php`, `pages/admin/{quality-reviews,recording-rules,recordings}/*` | G (16b) |
| `DataRights/{CallSection,OpenCallBlocker}.php`, `database/sample/CallSample.php` | D (16a), F (16b) |

`livekit-client` 2.26.3 (Apache-2.0) is the only new package; `@livekit/components-react` is not taken, because its look and its words are not ours. It is loaded on the call pages alone.

## Order of work

**0. Before anything (lead).** WP-12 on `main`; Joy: "accept plan"; **LiveKit 1.14.1 in the compose file as an own small commit** (CR-16-01), its check green. **Two real phones and a cheap one with Android 10, one afternoon, with a page of 100 lines** (list below): this can change decisions 14, 16 and 30, so it comes first. Answers into `verify-WP-16.md`.

**1. Lead alone (16a):** migrations, `CallServer` with its stand-in, `MayEnter`, states, doors, routes, all words of the shared lists. Failing tests first, races C1 to C4, C6, C9 to C11 red with the wrong shape.

**2. Side by side,** each in an own worktree, own test database: A `dorodi_test_wp16a_a`, B `..._b`, C `..._c`, D `..._d`. B and C work against the stand-in; A alone uses the real LiveKit of its own container.

**3. Stitching (lead),** two browsers with made-up camera (`--use-fake-device-for-media-stream`), then two phones. `verify-WP-16a.md`, verifier in a fresh context, pull request.

**4. 16b, cut from `main`:** **first try, before any code:** how is a new recorder warmed up (23)? Answered on 30 Dec: `gst-inspect-1.0` once in its start command. Then the lead: `PieceCipher`, bucket, recorder, `MayWatch`, the script and the folders for the locked container of WP-23a, races C5, C7, C8. Then E `dorodi_test_wp16b_e`, F `..._f`, G `..._g`. Stitching, phones, verify, pull request.

Rules for every group: as in plan-WP-12 ("Rules for every group").

## Proof

Failing test first. `PHP` = `php artisan test` in the image on the builder's own database, through `slot.sh light`.

| Check | Command |
|---|---|
| Every rule of the three migrations refuses a bad row and lets a good one through; the way back with rows inside | `PHP tests/Feature/Schema/Wp16SchemaTest.php` |
| Races C1 to C13 | `PHP tests/Feature/Schema/Concurrency/Wp16RaceTest.php` |
| Queues: the four jobs of a running call go to `calls`, the three of recordings to `recordings`, none to `default` or `media`; each has a worker in every environment; no job may last longer than its connection waits | `PHP tests/Architecture/QueuesTest.php` |
| One full `default` and one health film of 900 seconds on `media`: the look still comes every 15 seconds, and a finished track is sealed within a minute | `PHP tests/Feature/Calls/OwnQueuesTest.php` |
| Two call servers in `call_look_state`: the new start of one makes nobody on the other "gone" | `PHP tests/Feature/Calls/PresenceTest.php` |
| Each bucket uses the store of its own line; `recordings` on a second store: written, read, played, deleted there, and all other buckets untouched; a bucket without a line stops the start with its name | `PHP tests/Unit/Core/Files/BucketStoreTest.php` |
| Each query uses its index | `PHP tests/Feature/Schema/IndexUseTest.php --filter=Wp16` |
| The token: exact rights for each role; nothing left out; none for supervisor, stranger, ended link, child alone, locked doctor | `PHP tests/Feature/Calls/TokenTest.php` |
| Notices: wrong signature, changed body, **a patient's own token as signature,** old, twice, backwards, none at all: the tables end the same | `PHP tests/Feature/Calls/HookTest.php` |
| The gate does not open one condition short, each condition alone; **the browser of the patient gets no sound before it**; the patient alone for one minute: no track, no recording row, no file | `PHP tests/Feature/Calls/GateTest.php`; `npx playwright test calls/gate` |
| **Taken out is out** (real server): the old token and the token LiveKit gave are refused, a new one from us lets in; a phone without network while the gate opens comes back **and hears**, with an old token and with one of 10 seconds | `PHP tests/Feature/Calls/RemovedTest.php` (group `livekit`); `npx playwright test calls/removed` |
| **The locks of 16a:** under `APP_ENV=production`, and without sample mode, no token; no row says `mode_off` by itself | `PHP tests/Feature/Calls/PracticeLockTest.php` |
| Presence: there, gone, unknown (server away; LiveKit started anew with a dead browser still in its list; **the door shut by switch or lock for one minute;** **our own job stood still for 13 minutes, then one good look; asked for a token and never seen**); from the start and from `assigned_at`; a guest alone; a no-show is never written on "unknown" | `PHP tests/Feature/Calls/PresenceTest.php` |
| **Every end, against the real guards:** one case for each of the 19 rows; and: a call-back that nobody answers; two parts of 4 minutes; a break and an end in the talk before "Patient agreed"; consent taken back; "End" while `interrupted`; both leave and the look comes after 30 and after 310 seconds; 20 minutes of stand-still in a running clock; an answer in minute 16; the red line after 24 hours | `PHP tests/Feature/Calls/EveryEndTest.php` |
| The ring: in-app at once; SMS after 30 seconds, only while the doctor still waits in the open room; come in or declined in second 29, or the room closed: none; the bell of 45 seconds is over and the second try still goes out; each step once | `PHP tests/Feature/Calls/RingTest.php` |
| Second device: the first says so and stays out | `npx playwright test calls/two-devices` |
| Invitation: wrong five times, too late, another account, terms not ticked | `PHP tests/Feature/Calls/InviteTest.php` |
| Weak network, 200 kbps down only: from the fifth second on 95 of 100 sound packets arrive for one minute | `npx playwright test calls/weak` |
| **In the call in under 5 seconds:** from "Join" to the first sound, ten times, the slowest counts | `npx playwright test calls/time` |
| The real recorder, film with a clock and a beep: a call with one change of pieces; sound within 0.2 seconds of the picture along the whole film, also when a newly started recorder has just said "ready", no second missing or twice at the seam | `PHP tests/Feature/Calls/RecorderTest.php` (group `recorder`) |
| Recorder dies, **call server killed,** store away, store full, answer lost: no silent gap, no track twice, nothing in clear after 15 minutes, in `intake`, in the cutter's folders and in the recorder's `backup` folder; **store away for two minutes: the sender brings the files, the tracks become `complete`; the sender dies between sending and deleting: the file is sent again and sealed once; its key can read nothing** | `PHP tests/Feature/Calls/RecorderTroubleTest.php` (group `recorder`) |
| A phone connects anew in the middle: `gap_ms` below 3,000, "Recording starts again" on both pages | `npx playwright test calls/reconnect` (group `recorder`) |
| 32 starts within 5 seconds in 20 rooms: every sound track runs after 2 seconds | `PHP tests/Feature/Calls/RecorderLoadTest.php` (group `load`) |
| **From inside the recorder** the app, its Valkey and PostgreSQL cannot be reached | `scripts/check-recorder-reach.ps1` |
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

1. iPhone and Android, one on a mobile network, one on WLAN, then both on two different mobile networks: does the call come about, and by which way (UDP, TCP, TURN)? **Then "TURN only", every other way shut.**
2. The phone rings (an ordinary call) in the middle; the screen is locked; the page goes to the background and comes back.
3. The phone is turned round: does the picture stand right for the other, **and does the recording play to the end?**
4. The iPhone's own echo cancelling with the loudspeaker; a headset is plugged in and out.
5. From WLAN to mobile network while talking.
6. The two films side by side on an old iPhone.
7. Battery and warmth after 15 minutes; how much data was used.
8. A cheap phone with Android 10: does Chrome offer H.264 for sending? If not, is VP8 good enough, and how long does the copy for watching take?

The same in Barguna, on the networks people have there: WP-26.

## Rollback

- **The door:** the setting `calls.enabled`. Off: no new tokens, running calls go on, bookings say "calls are not possible at the moment", nobody is written as a no-show (the fourth reason in 11).
- **16a:** revert, `migrate:rollback` to 016000 (tried with rows). WP-12's "unknown" and "practice" come back.
- **16b alone:** with real patients never by going back: without the recorder no call. Old code cannot read sealed pieces, so `FileStore` with `PieceCipher` goes out one release before the first sealed file.
- **LiveKit back to 1.13:** no. It opens the holes again, and people who were taken out could come back (5).
- **What cannot be undone:** a recording that was deleted after a "no", a view, an SMS.

## Risks

1. **Real phones behave otherwise than the test browser.** The iPhone above all. Guard: step 0 with two phones before the build, not after.
2. **The recorder is one machine.** It is full or it dies: see decisions 23, 25, 26. It never runs on the machine of the database in the real operation.
3. **The size is L and touches WP-12, WP-17, WP-19, WP-20.** Guard: the interfaces below are fixed first; two pull requests.
4. **The network in the country** is measured by nobody yet. Guard: numbers per call from the first day (20), the test in Barguna, TURN on 443 tried before the first patient (40), and nobody pays who tried and could not get in (11).
5. **Two films that run apart.** Guard: the sound of the doctor is the clock, corrected above 0.2 seconds; the test measures it.
6. **The recorder at the full hour.** 32 starts at once decide whether the doctor waits. Guard: decision 25 and the load test before the merge of 16b.
7. **Examinations on film** are the most delicate data we have (C-11). Joy decided for picture as the default (CR-10). The doctor can ask the patient to switch the camera off; admin can set "sound only" for a speciality with one row.

## Where the documents disagree, and what this plan follows

| Point | One says | Another says | We follow |
|---|---|---|---|
| Room | spec/03 l. 668, spec/05 l. 610: one per consult | a new room makes every old token worthless | one per try (2) |
| Taking a token back | docs.livekit.io: "Cloud" only | release 1.14.0 (#4344) and our test: also on an own server, off by default | on (5) |
| Identity | spec/05 l. 617: person plus device, name as display name | same | place of the person, no name (3, 4) |
| `canSubscribe`, `canPublish` | spec/05: true from the start | FR-CALL-09: the call is recorded from start to end, not the waiting | both false; send from "Start" on, hear from the gate on (8) |
| TURN with TLS | spec/01 l. 121, 387: port 443 | one address, and the website has 443 | 443, sorted by name (40) |
| Data channel | spec/05: allowed "for signalling" | nothing uses it | off |
| Who steers rooms and recorder | build-readiness l. 35: the Python service | that service comes with WP-20 | PHP, nine small calls, measured working |
| Hash of a recording | spec/03 l. 673: when `egress_ended` arrives | a notice carries no hash and may never come | when we seal it (27) |
| Replay | spec/05 l. 262: HLS address for 5 minutes | plan-WP-10 24a: pieces of 1 MB | pieces |
| Lock of recordings | `Bucket.php` l. 26 to 29, spec/01 9.1: the storage does it | Garage: 501 | we do it (27, 28) |
| `secure_copy` | `recording_requests`, spec/03 | "no download for any role" | not built (36) |
| Versions | build-readiness l. 34: LiveKit 1.13.11, Egress 1.15.0 | security release 1.14.0 | 1.14.1 and 1.16.0 |
| Retention jobs | build-readiness l. 115: WP-25 | BR-07 belongs to FR-CALL-09 | the job for recordings here, all others there |

## Beside the call: where the build differs from this plan (group D, 30 Dec 2026)

Agreed with the coordinator on 30 Dec 2026.

1. **A paper is a picture (decision 19).** A PDF becomes one picture a page on the device, 10 pages at most, so `kind` is always `image`. Why: the record of the patient takes PDFs in the same way (plan-WP-18 decision 7, CR-30), and a file that somebody sent never reaches another person as it came. Ten, because one login may send 30 pictures an hour.
2. **A second address for the picture of a paper,** `/console/calls/papers/{file}`, beside `/app/calls/papers/{file}`. Why: the doctor is signed in on the console, and a session of the console opens no address of the app.
3. **NEW setting `calls.chat_before_minutes`** (30, 0 to 120). Why: decision 19 says "30 minutes before", and no value of the business stands in the code.
4. **The notice `call.invited` stands in the shared lists:** `NoticeRules`, `NoticeAddresses`, the seeders of the notices and of the consent texts, and the sentence about consents on the website. Why: each of them has a test that wants every notice and every text in it.
5. **How often somebody may be invited** uses the numbers of `rate_limits.otp_send.per_phone` (5 in an hour), in two counts of their own: for the number, whoever invites, and for the one who invites, whatever the number. Why: `rate_limits.invite_sms` allows one SMS a day to a number, and an invitation into a call that is running must be repeated at once. The count of the number is silent (it would tell who has an account), the other one says `invite_too_often` (429).
6. **`/admin/consults` is for the staff alone.** The "own shift" of a supervisor cannot be reached there, because a doctor has no way into the admin area. It belongs to the console (WP-19).
7. **A consult of which nobody can say who was there** leads from the list of the office to the page of the booking. It is answered there (`POST /admin/bookings/{booking}/no-show`, WP-12b), because the rule that moves the booking is its own.
8. **What a guest sees (decision 6, narrower).** A guest reads and writes only while the lines are open, and sees only the lines and papers since their own yes. It ends 60 minutes after the call (NEW setting `calls.guest_read_after_minutes`, 0 to 1440), because a doctor may forget to close the consult. The page of the inviter says so. Why: they were asked into one call, not into what was written before it, and not for ever.
9. **Who read it.** A doctor who asks for the lines or the list of papers stands in the access log, once in 15 minutes for a consult; each picture that is opened has its own line.
10. **A paper that the record lets go.** The line of a call holds no file (`FilesPointedAt::HOLDS_NOTHING`): when the record deletes the paper, everybody sees "This paper is no longer shown" and no address gives it any more, and when its bytes may go they go. When that is stays with plan-WP-18 decision 52: a paper of a consult is a part of the health record and waits for its years.
11. **Migration `2026_12_30_016100`:** a door in `call_messages` for the reset of sample data, for the consults of sample persons alone, asked in the trigger. Why: one line written on a practice machine would keep the consult, its booking and its doctor for ever.
12. **The Vault writes the paper of a call,** not the module of the calls: `KeepConsultPaper`, `StoreConsultPaper` and `ConsultPapers` stand there, and `Calls/Actions/Papers` asks the rights, holds the locks and writes the line. Why: no module names the models of another one (RulesTest). For the same reason `Accounts/Actions/Consent/GiveCallTerms` holds the yes of a guest, and `Booking/Support/CallHeads` what the office reads of a booking.
13. **Two more columns in the map of data about persons:** `call_invites.phone_hash` and `phone_last3`, emptied when the patient is deleted. An invitation that nobody took holds nothing but a number, so it goes with the patient and also with whoever has that number: when they are deleted, their number goes out of every invitation others sent to it, before their login loses it. The copy of their data says that they were invited, when, and how it ended, never whose consult it was. Tables that hang on a consult and name no person are listed in `CallSection::STAYS_WITH_THE_CONSULT`; `CallTablesCoveredTest` asks the database for them and names who handles the rest (WP-12c, WP-16b, WP-19, WP-20).
14. **The check of the copy knows two more kinds** (`Accounts/Support/Export/FhirShape`): `Encounter` for a consult and `Communication` for a line beside it, each of the one person of the file. Why: a copy with a kind that the check does not know is never handed out.
15. **When another doctor takes over** (decision of the coordinator, 30 Dec 2026): the next doctor of the same consult sees the lines and papers of before, and what the first doctor wrote keeps that doctor's name. Everybody else in the call, a guest too, reads one line between the messages, "Dr. X has taken over. They can see what you have sent here." It is no row of `call_messages`: the answer of the messages carries `takenOver`, from `consults.doctor_changed_at`, and it is null until the new doctor may read (while nobody has the patient, and after a pass before the yes of the patient). A guest who took their invitation after the change hears nothing of it.
16. **"A doctor now" in the office and in the numbers:** the place of a doctor whose patient went on (`removed_reason` = `other_doctor`) is shown with its end, and the minutes of that doctor are not in the sum of the call. Why: they were in no call with the patient. On the list of a day such a consult stands where its doctor came, and until then where the patient came into the line; migration `2026_12_30_016110` gives `queue_entries` the index for it.
17. **A patient whose account is switched off, removed or erased:** neither the doctor nor a guest reads the lines or the papers any more, and an open picture stops at its next fetch (plan-WP-18 decision 63). The file of a paper stays with the consult at a deletion and goes with the consult when the years of the record are over (plan-WP-18 decision 52).
18. **The number of an invitation goes early** (decision of the coordinator, 30 Dec 2026): `calls.invite_number_days` (NEW setting, 7, from 1 to 30) after the consult was closed, `ForgetInvitedNumbersJob` (03:55 every night) empties `phone_hash` and `phone_last3`. A row nobody took is nothing but a number, and the database lets none stand without one, so that row goes. A consult that was called off is never closed: its days count from the calling off. A legal hold on the patient keeps the numbers.
19. **The list of what waits for the office** has no age limit: a consult nobody could judge stays until somebody has answered. The page asks for the 50 oldest at once and says when there are more.
20. **The copy of a person's data says how a consult ended** (coordinator, 30 Dec 2026): enough, not enough or not decided yet, and closed with or without a prescription, in our words. The sentence of the doctor (`service_outcome_note`) and the reason for closing (`close_reason_enc`) do not stand in it: plan-WP-17 decision 24 says that a reason is for us and the doctor, and the copy may go to a parent. Whether somebody who asks for them must get them is a question for the lawyer.

## Change requests (decided by the lead, 24 Dec 2026)

- **CR-16-01, yes:** LiveKit 1.14.1 as step 0 of this package, an own small commit. The local server listens on 127.0.0.1 only; 1.13.11 must not reach a server.
- **CR-16-02, yes: the same false belief for the other buckets** (`Bucket.php` line 35). `ClinicalDocs` goes to `Envelope` with **WP-13**, because receipts are the first papers there; `Backups` are sealed by their own tool (WP-25); the originals of `HealthVideos` get `Pieces` once 16b is there; `Staging` gets `Envelope`. The disk of the real server is encrypted as a whole. The false sentence in `Bucket.php` is corrected in 16a.
- **CR-16-03 to 05, yes:** a room per try, no names, no rights before the gate (spec/03, spec/05); `recording_replays` without purpose and HLS, `quality_reviews` with empty points while handed out; PHP steers the rooms (build-readiness line 35).
- **CR-16-07 (26 Dec 2026):** the queues `calls` and `recordings` (spec/01 l. 272 names six queues), a store for each bucket (spec/01 9.1), a row per call server in `call_look_state`.
- **CR-16-06, decided:** TURN on 443, sorted by name on one address, is the normal case on the real server (WP-25 list).

## Interfaces: what the next packages may rely on

- **WP-12** gives: `OpenConsult`, `MoveConsult`, `RecordingModeFor`, `ServesConsult`, `CallPresence`, `PatientLine::end()`, `CancelBooking` for the system, the booking states. WP-16 binds `CallPresence`, asked with the moment it counts from (`doctor`, `patient`, `both`, `nobody`, `unknown`, each with the times), and `ServesConsult`, and takes out "practice: end".
- **WP-14:** the transaction that has written both `ended_at` and `service_outcome`, whichever comes last, also when the office decides later, calls `ConsultFinal::credit(bookingId)` (a contract of WP-14, with an empty default until then). A forgotten call is healed at night by WP-14's own job.
- **WP-13:** WP-16 owes money only through `RefundDoor::owe(...)`, with `call_not_enough` or `consent_refused`. The rule of the release, word for word as in plan-WP-13 decision 37: **"Released when (the consult has `ended_at` AND `service_outcome` is not empty) OR a patient's no-show with the fee kept OR a late cancel; 7 days; no debt open; no hold."** (A hold is WP-13's door `EarningHolds`, for an open complaint; nothing for us.) Empty means: the office has not decided. NEW reason word of the system: `call_not_started`.
- **WP-15:** sends "join soon" by itself. The SMS "your doctor is calling" goes through one call: `notify(..., 'call.ringing', once: ring id, validUntil: +2 min, notBefore: +30 s, about: ring)`. WP-16 binds WP-15's contract `StillTrue` for a ring: **the doctor still waits in the open room, and the patient has neither come in nor declined.** Not the 45 seconds of the bell: a second try after a stopped worker comes after 60 to 75 seconds and must still go out. `call_rings.sms_at` is written when WP-15's event `MessageSent(about)` comes, not before. It also binds `RecordingBasis` for complaints.
- **WP-17:** `consults.status = 'ended'` is the start of its work, with or without a `service_outcome`: only the money waits for that; `consults.video_seconds` (12); `ChecklistState::open(consult)`; it closes the consult. Notes may be written while the call runs.
- **WP-19:** the call as a component `kit/call/room` with no page around it; `DoctorCallState`; the event `ConsultCallEnded`.
- **WP-20:** `ListenerToken::for(consult)`: hidden, may hear, may not send, only after the gate, only when `AiListeningStatus` said yes at the start and `DoctorConsentStatus` holds; the map from track to person and role; the events `ConsultCallStarted`, `ConsultCallEnded`, `AiListeningChanged`, at which the listener is removed. Its text lines use the clock of the recording (`offset_ms`), so a line can open the recording at its place. If the listener fails, the call goes on.
    - **What 20b builds on, settled 30 Dec 2026 with the lead.** One row of `recording_tracks` is ONE sealed piece, so its id is called `pieceId` everywhere outside; there is no id for "the whole track".
      - Event `RecordingPieceSealed` (consultId, recordingId, pieceId, participantId, kind, pieceNo, offsetMs, durationMs), after the commit. It may come twice: key on `pieceId`. With a consent by voice it waits for "Confirmed".
      - Event `RecordingFinished` (consultId, recordingId, status): the call is over and no piece is on its way any more. A late piece sends both events again.
      - `Support/OpenPiece::bytes(pieceId, purpose)` gives the plain bytes, one MB at a time. **Kept is not the same as listened to (CR-07):** the caller names the purpose, `replay`, `review` or `transcript`, and the consent for that purpose is asked at every opening. `transcript` needs the yes the consult began with, that the patient has not taken it back since, and the doctor's consent; `review` needs an open review of this consult; all three refuse a deleted piece and a consult that ended with `consent_withdrawn`.
      - A person who opens leaves a line in `recording_access_logs` (35). A machine leaves one line in the audit log for each consult (`recordings.transcript_opened_at`), not one for each piece.
- **WP-23:** keeps the queue `media` for itself; nothing of ours runs there (27). It builds the locked container (32); `FreeRoom` is asked here too, with the floor of recordings.
- **WP-24:** the health worker's way in; the incident as `RecordingBasis`; the monthly list of staff views.
- **WP-25:** TURN on 443 sorted by name, ports and names (40, 41); a password on the app's Valkey; encrypted disk; how to change the secret of the call server in minutes; `intake` in no backup; the sender beside each recorder (27); `RECORDINGS_WORKERS` for each server; monthly update of LiveKit and Egress, their logs 7 days.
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
6. Consent by voice: we write the patient's or the manager's login as the giver and the doctor as the one who heard it. Is that enough as proof? Who has no login signs on paper first: right?
7. A patient says in the middle of a call "I take my consent back". The call ends. What becomes of the part that is recorded? Until your answer it is kept and locked like every other one.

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
| From our question to the first written second | 0.25 to 0.59 seconds in 42 of 48 recordings; 1.7 to 3.3 seconds in the six that came first after a recorder was newly set up. So the recorder is warmed up before it reports for work (30 Dec: `gst-inspect-1.0` once is enough, decision 23) |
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
| 12 recordings asked within seconds | the first 4 started at once; of the next 8, six had to wait 2.5 to 14 seconds for an answer. The recorder was not busy (60 to 90 percent of ONE of its three processors, 260 MB): it counts every recording with 0.5 to 1 processor and 1 GB in advance | with the measured costs in its settings (`track_cpu_cost` 0.15, `track_memory_cost` 0.1 and the two for sound) 11 of 12 questions were answered in 0.06 to 0.68 seconds, **one took 2.5**; 81 percent of one processor, so 0.07 for each recording; 259 MB. Decision 25 |
| PASSTHROUGH in small pieces (HLS) | refused: 400 "invalid field: passthrough output" | decision 23 |

**Second round, after review R1: two real browsers** (Chromium 156, no screen) with `livekit-client` 2.26.3 and tokens of our own. Their picture is a clock of 16 fields, their sound a beep at every full second whose pitch says which second. Scripts and logs `t2` to `t7`, `m11.py`, `film.py`, same folder.

| What we did | What happened |
|---|---|
| Everybody enters without rights; "Start"; recordings; gate (as decision 8 builds it) | works; the numbers stand in 8 |
| Removed, then the old tokens again | without `revoke_token_ts`: 107 seconds old refused, 17 seconds old **let in**. With it: all four refused (14 to 128 seconds old) |
| Gate opened while a phone had no network | refused with its old token, back with a new one after 2.7 seconds. The same cut without a change of rights: back by itself |
| **LiveKit killed,** about 15 seconds away | same room, same id; both browsers back 6 seconds after the start, with new tracks; the four recordings had ended by themselves, files of 177 seconds, whole up to the kill |
| The same, about 45 seconds away | both back after 7 and 14 seconds, by themselves |
| LiveKit killed, and the patient's browser with it | the patient stood in the list as `ACTIVE` until our test ended, 2 minutes. The room's own number of people was right |
| A browser dies without a goodbye | in the list for 21 to 29 seconds more. The room is gone 20 seconds after that (`departure_timeout` 20) |
| Three pieces of four tracks, 5 seconds of overlap | 12 pieces: `started_at` wrong by 13 to 69 ms, "end minus length" by 33 to 128 ms. 8 seams by the packets: sound right to 1 ms, picture to 25 ms |
| **One film of three pieces, for both persons,** warm recorder | 91 and 94 seconds. Every beep once, none missing, none twice; the picture's clock never goes back and never jumps more than 0.10 seconds. **Sound and picture are at most 41 ms apart, at the end as at the beginning.** Glued one after the other instead, the error grew by up to 27 ms at every seam. The output of this run was not kept; `film.log` and `film2.log` are of the next row |
| **The same with a recorder started a minute before** (`t8.log`, 68 and 70 seconds) | by `started_at` alone 0.45 and 0.55 seconds apart to the end; counted back from the second piece at most 16 ms from the seventh second on, up to 0.5 in the first seconds. No beep missing or twice, no jump over 0.06 seconds |
| Gate opened while a phone with a token of 5 seconds had no line | 7 seconds away: same place, hears at once. 40 seconds away: let in again, may send, may not hear; rights set again: hears |
| LiveKit's start time on its metrics port | readable, half a second from what Docker says |
| A picture in VP8 | recorded as `.webm`, without cutting anew |

ffmpeg warns about single pictures with the same time when it reads the film; the older film of the first round had that too. What old phones do with it: point 6 of the list for phones.

**Is a recorder dead?** Killed at 14:02:49, its place in the room was gone at 14:03:09, and a notice `participant_left` came for it. (`ListEgress` cannot be used for this: see the row of the killed recorder.)

**The recorder runs without any extra right** (`--cap-drop ALL`, `no-new-privileges`), because it never starts its built-in Chrome for single tracks. Its image has 3.81 GB.

**What was not measured:** how long one piece takes to seal and how many workers that needs, the sender beside the recorder, a second store, a second call server (also how LiveKit tells on which server a room lies), real phones, mobile networks, TURN, a line of 200 kbps with `allow_pause`, 32 starts at once and a cost of 0.07, more than 6 people at once, one hour without a break, how long a VP8 film takes, the reach from inside the recorder. Each has its place in "Proof" or in the list for two phones.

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

Three questions. Each has a recommended answer. If you agree with all three, "default" is enough.

1. **How long do we keep the video of a call?** Every call is recorded, video and sound. You decided to keep recordings for 5 years. Video takes nearly all the space, sound almost none. The sums are what the space costs per month if we rent it from a storage company, for 100 calls a day of 15 minutes each.
   - (a) **Recommended:** video 1 year, sound 5 years. Grows to 7,500 to 20,100 BDT a month. The sound keeps every word, and it costs less than a quarter of (b). The lawyer must agree before real patients come.
   - (b) Video and sound 5 years. Grows to 33,600 to 90,000 BDT a month.
   - (c) Video 90 days, sound 5 years. Grows to 2,600 to 6,900 BDT a month.
   - You can change it later. As long as you have not answered, we keep both for 5 years.
2. **The recording does not work. May the doctor and the patient still talk?** You want every call recorded. But a patient may need the doctor now.
   - (a) **Recommended:** yes. The computer tries for 30 seconds to start the recording. Then the doctor may begin without it. Both read "This call is not recorded", and our office is told at once. If the recording stops in the middle, the call also goes on.
   - (b) No. Without a recording there is no call. If it still does not work after 15 minutes, the patient gets all the money back.
3. **May doctors see how their calls were judged?** Every night the computer picks 5 of 100 calls. Your senior doctor watches them, gives 0 to 100 points and writes a remark.
   - (a) **Recommended:** yes. Doctors see the points and the remark for their own calls, but not who wrote them. Nobody gets better without knowing.
   - (b) No. Only the senior doctor sees them and talks to the doctor.

**Already decided this way. Say no if you disagree:**
- **Nobody can switch the recording off during a call.** Who does not want it ends the call. For an examination the doctor can ask the patient to switch the camera off.
- **A call breaks off, and the doctor does not tell us whether the patient got enough.** We wait 15 minutes. If they had talked for 5 minutes or more, the call counts and the doctor is paid. If it was shorter, or if it was the doctor who left, our office decides. Until then nobody gets the money.
- **A patient tried to come into the call and could not, or left before it began.** The patient does not lose the money by itself. Our office looks at it and decides.
- **Your office gets a list of these cases.** It turns red when one waits longer than 24 hours. Somebody must look at it every day.
- **The disk fills up.** 100 calls a day need 21 GB. With 1,000 GB free it is full after about 47 days. Before that we stop recording, and prescriptions still work. So the size of the disk must be decided before real patients come.
- **The patient walks from Wi-Fi to mobile data during a call.** Up to 3 seconds can be missing in the recording. The page says so.
- **One device at a time.** If the patient opens the call on a second phone, the first one leaves the call.
- **On the website a call rings only while our page is open.** Otherwise the patient gets an SMS. Real ringing comes with the app.
- **Patients can watch their recording for 7 days.** After that they can ask, and if the senior doctor or an admin agrees, they can watch it for 3 more days on our page. They never get a file, because nobody can take a file back.

## Gate

- [x] Plan review R1 in a fresh context; findings folded (table at the end)
- [x] The same reviewer has read the changed places (R2); findings folded
- [x] The lead has read the lines changed after R2 (25 Dec 2026)
- [x] The lead: CR-16-01 to CR-16-06; WP-23a builds the locked container (32)
- [x] Joy: questions 1 to 3 as recommended (26 Dec 2026); "Told to you" stands
- [x] Joy: "accept plan" (Joy, 26 Dec 2026, on "default, accept plan 13, 14, 15, 16 and 17": "default, make sure in future scaleable and changeable")
- [x] Joy's condition: it must scale and stay changeable. A fresh reader checked the plan on 26 Dec 2026, every finding is folded in or stands in "When we grow", the lead has read the changed lines. No answer of Joy changed
- [ ] WP-12 on `main`
- [ ] Step 0: two real phones, answers in `verify-WP-16.md`

Before real patients (not before the build):

- [ ] The lawyer: the seven points; `invitee_call` and the words about the recording read
- [ ] The medical lead: the five points
- [ ] The database of the real server is not process 1 of its container (`init: true`), or runs without a container. No compose file for that server exists yet (WP-25). Its `recovery_init_sync_method` stays as Postgres has it
- [ ] Encrypted disk; TURN on 443 tried with "TURN only"; a password on the app's Valkey; the recorder on a machine without the database (WP-25)
- [ ] The network test in Barguna

## Pages read (all on 24 Dec 2026)

docs.livekit.io: "Webhooks and events", "Tokens and grants", "Connecting", "Ports and firewall", "Self-hosting: Egress", "Egress API", "Benchmarks". GitHub: livekit/livekit releases 1.14.0 and 1.14.1 and pull request 5335; livekit/egress README and release 1.16.0; livekit/client-sdk-js README, release 2.26.3 (8 Dec 2026) and `DefaultReconnectPolicy.ts`; livekit/components-js; agence104/livekit-server-sdk-php 1.3.5. Licences of server, Egress and browser library: Apache-2.0. Garage reference manual: "S3 compatibility", "Configuration", "Monitoring".

## Review R1

By a fresh reader, 24 Dec 2026: NOT READY, 0 BLOCKER, 8 HIGH, 11 MEDIUM, 7 LOW. All 26 taken, after the lead's rulings. Numbers in brackets are decisions.

| Finding | What was done | Where |
|---|---|---|
| H1 A removed person comes back | LiveKit takes tokens back; needs our own time, or one minute stays open; a phone that reconnects while the gate opens IS put out and fetches a new token: all measured | 2, 5, 6; test "Taken out is out" |
| H2 The recorder reaches queue and sessions | own Valkey, own network; the table says that it holds LiveKit's secret | 21, threat model, WP-25 |
| H3 Recorded while waiting alone | nobody may send before "Start" | 8, 22, `GateTest` |
| H4 Three ends hang for ever | one table of every end, one clock in its own column. **Other than the ruling in one point:** when it was the doctor who went and never answered, the office decides, also after 5 minutes | "Every end", 17, 016000 |
| H5 Empty room read as "server down" | `departure_timeout` from our setting. **Narrower than the ruling:** a new start of LiveKit is no end at all, because the room lives on (measured) | 18, "Every end" row 11 |
| H6 Our own side stood still | a hole of 60 seconds between two looks = `unknown`, also when no room was open | 10, 11, `call_look_gaps` |
| H7 Tried and could not get in | `unknown`, the office decides, no money moves | 11, "Told to you" |
| H8 16a alone on a real website | two locks, reason `practice`, `calls.enabled` off until 16b | 8, 42, `PracticeLockTest` |
| M1 Numbers of the recorder | line corrected; 32 starts counted; cost 0.07; changes of pieces spread | 23, 25, "Measured", load test |
| M2 New track in an open gate | heard when it is recorded, at most 3 seconds later, and the page says it | 8, 26, `/call/published` |
| M3 TURN on 443 | the normal case, sorted by name; reason corrected | 40, "Where the documents disagree", phones 1 |
| M4 Sound first | `allow_pause` on, the received picture goes first, a number in the test | 15 |
| M5 Call server killed | measured three times. Found on the way: its list of people is not true afterwards | "Measured", 10, "Every end" rows 6 and 12 |
| M6 Giver of the spoken consent | login of the patient or manager; the doctor in an own column; without a login paper first | 24, 016000, lawyer 6 |
| M7 Promises to WP-13 | `RefundDoor`, `ended_at`, `PatientLine::end()` | 17, "Every end", Interfaces |
| M8 Presence for "a doctor now" | asked with the moment it counts from; who counts as the patient's side | 11 |
| M9 Disk | own floor below that of films; unreadable number; days until full | 25, 39, "Told to you" |
| M10 Clear film at two more places | cutter's folders in memory, emptied by start and age; Garage's 10 minutes said | 27, 32 |
| M11 Joining not proven | measured with a clock and a beep. **The rule changed:** "end minus length" is dropped, the packets decide | 23, 30, "Measured" |
| L1 Phones without H.264 | such a phone sends VP8, recorded as it comes: measured | 14, phones 8 |
| L2 Gate measured another way | run as it will be built, with two browsers | 8, "Measured" |
| L3 Consent taken back in the call | the call ends; the recorded part: lawyer 7 | lawyer's list |
| L4 Signed out in the call | the call page counts as use, both sides | 18 |
| L5 Join token as a notice | refused without the `sha256` claim | 9, `HookTest` |
| L6 "Sees and hears" | a sentence for the doctor to say, and both pages show it | 26 |
| L7 Egress is one day old | open issues read again before 16b | 21 |

## Review R2

By the same reader, 24 Dec 2026: NOT READY, 0 BLOCKER, 2 HIGH, 7 MEDIUM, 6 LOW. All 15 taken, with the lead's choices.

| Finding | What was done | Where |
|---|---|---|
| H1 The table divides by the gate, the database by the state | divided by the state of the consult, each row with the step the guard sees; "call again" leaves it `interrupted`; every new room has a clock; together = sum over all rooms; rows for the spoken consent and for consent taken back | "Every end", 17, 24, C11, `EveryEndTest` |
| H2 An empty outcome waits for ever | list, notice, number and age on the health page, red after 24 hours; WP-17 begins at `ended`; the doctor's late answer is kept as a statement | 11, 17, 39, row 19, routes |
| M1 The release rule in two plans | the common sentence, word for word | Interfaces, WP-13 |
| M2 Our own outage lets the clock run out | a hole moves the clock by its length; both never back after it: the office | 17, rows 12, 17, 19 |
| M3 Row 2 gave the wrong answer to three people | who went first decides; instant patients go back to the first place; word of the system: `call_not_started` | rows 2 to 4 |
| M4 The doctor ends after 40 seconds | the same question under `calls.enough_minutes` | 17, row 8 |
| M5 Back in the room, but deaf | tried with a token of 5 seconds, and it is so after 40 seconds away; the look and `participant_joined` set the rights again; sentence corrected | 5, 10, `RemovedTest` |
| M6 30 minutes are not longer than any token | the largest value of the setting goes to 20; a test compares | 5 |
| M7 A no-show while the door is shut | fourth reason for `unknown` | 11, `call_look_gaps`, Rollback |
| L1 Who went first | when nobody can say it, the doctor | row 11 |
| L2 "Nobody pressed Start" | "the gate never opened" | row 4 |
| L3 Locks at the token route only | also at `start`, `ring`, `call-again` | 8, routes |
| L4 Two keys for one job | the list has the key of the answer | routes |
| L5 Two measurements without a log | start time read; two films on a cold recorder logged (`film.log`, `film2.log`); the first film is named as not kept | "Measured" |
| L6 The cold recorder | measured again with a sound that cannot drift. The reader was right about the picture (first seconds only); the sound IS wrong, by half a second, to the end of the piece. The join now corrects it | 23, "Measured" |

After R2, from the review of plan-WP-15: WP-15 sends "join soon"; the SMS of the ring goes out only when the ring is still open (Notices, Interfaces, `RingTest`).

**Also folded in, 26 Dec 2026, from the reading for "scaleable and changeable":** the queue `recordings` (27), the queue `calls` (10), the sender beside the recorder (27), a store for each bucket (27), a row per call server (016000, 10). No answer of Joy changed.

## When we grow

The numbers are estimates from "Measured", not a load test. "A day" means consults a day; we start at about 100.

| What | Sign that it is time | About when | What to do |
|---|---|---|---|
| **The disk** | the health page says "full in less than 30 days" | from the first day: 1,000 GB are full after about 47 days at 100 a day | a bigger disk, or the recordings alone to a storage company (27); keep the picture for a shorter time |
| Workers for the recordings | the oldest job on `recordings` is older than two minutes | 500 to 1,000 a day (one piece a second at about 75 calls at once) | a higher `RECORDINGS_WORKERS`, then a second machine with its own number |
| The recorder | "recorder full" on the health page, a doctor waits after "Start" at the full hour | 300 to 1,000 a day | machines of their own: about three at 1,000 a day, each with its sender |
| The quality review: 5 of 100 are 15 films a day | reviews wait longer than a week | 300 a day | a lower `quality.sample_bp`, or a largest number a day (a small setting more); more medical leads |
| The look every 15 seconds, one job per room | the oldest job on `calls` is older than 15 seconds | 75 calls at once, about 1,000 a day | one job for 20 rooms, then more workers |
| The office's list of cases to decide | a case waits longer than 24 hours | 1,000 a day (some cases in 100 calls) | more people; look at which reason comes most and repair that |
| One call server | its processor stands above 70 percent | 5,000 to 10,000 a day | a second LiveKit with the same Valkey and its row in `call_look_state`. First find out how it tells on which server a room lies |
