# Plan: WP-20 AI service (Python, practice AI first), written text of the call, drafts for the doctor

- Change id: 0001-health-app-build, WP-20 (reads build-readiness.md rows WP-16, 17, 19, 20 and D-10; requirements.md FR-AID-01 to 08, FR-BKG-08, FR-VLT-06, FR-ACC-18, BR-01, BR-02, BR-09, DR-10, CR-07; spec/02 section 13, spec/03 7.6 and 9, spec/05 M12, spec/07, spec/08 2.12; plan-WP-12, 13, 15, 16, 17, 18; the repo CLAUDE.md; the code at a75825170)
- Status: **ACCEPTED 29 Dec 2026** (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults). Own review folded in (table at the end). The guards and four races were tried on a database of their own ("Tried"). The lead reads this before the build starts
- Branches: `wp/20a-ai-service`, `wp/20b-ai-drafts`, `wp/20c-ai-live`, one after the other. **20a needs nothing that is missing today and can start at once.** 20b needs WP-16b (recordings), WP-17a (prescription page) and WP-19a (notes and the page `/console/consults/{consult}/work`). 20c can wait without harm
- Size L. Paths are under `apps/server` unless they say otherwise. A migration is named by its number (020000 = `2026_12_29_020000`)

## What you get at the end (plain words)

**A small AI service of our own.** It is a separate program in Python. It has no password to our database, none to our files, and no way out to the internet. Our server hands it one task, gets one answer, and keeps the answer itself.

**A practice AI.** It gives prepared answers, always the same ones. With it everything can be built, clicked through and tested without any company, key or cost. Its text stands under the words "Practice text, not from this call". On a real website it does not answer at all, so no made-up line can ever reach a real patient's record.

**Before the call** the doctor sees a short summary of what the patient wrote and said, and each line says where it comes from.

**After the call** the doctor finds a written text of the talk, a draft of the note, proposals for the prescription and advice in Bangla. Each line shows how sure the AI is and opens the sentence it comes from. What was not heard is marked. The doctor takes, changes or throws away each line. **Nothing of it reaches the patient unless the doctor takes it and signs.**

**When the AI is away** (switched off, broken, too expensive today, not wanted by this patient) the doctor works by hand, and every page says why. No step ever waits for it.

**Later in the same package (20c):** the text while the call runs, small hints for the doctor, a second kind of AI on our own machine, the test that a real AI has to pass, reading a photo of a prescription.

**What does not come here:** the AI helper for patients (WP-21); any outside company. For that a contract, a key and another yes of yours are needed ("What needs the owner").

## Main way first

| Part | Holds | Worth seeing alone? |
|---|---|---|
| **20a** | service, practice AI, signed talk between the two, tasks, stop at faults, cost of each day, page "AI" of the office, summary of the voice note, brief on `/console/bookings/{booking}` (that page stands today) | yes |
| **20b** | text of the call from the recordings, note, medicines, advice, taking and changing, what the doctor changed, end of old words | yes, the heart |
| **20c** | live text, hints (off by default, spec/07 7.4), AI on an own machine, evaluation, photo of a prescription (off) | later |

DR-10 says so too: the draft after the call first, the live text after it.

## Requirements and where each is built

| Id | Where |
|---|---|
| FR-AID-01 brief | 20a, 11 to 13 |
| FR-BKG-08 summary of the voice note | 20a, 11 |
| FR-AID-02 listen silently, text of the call | 20b from the recording (14 to 16); live 20c (24) |
| FR-AID-03 hints | 20c (25), off |
| FR-AID-04 note and prescription as drafts | 20b (17 to 20) |
| FR-AID-05 advice in Bangla | 20b (17, 19) |
| FR-AID-06 how sure, source line | 20b (17, 18), a CHECK in the database |
| FR-AID-07 what the doctor changed | 20b (21) |
| FR-AID-08 change the vendor by a setting | 20a (4, 5: one contract, the same tests for each adapter); 20c brings the second adapter and the evaluation (26, 27) |
| FR-ACC-18, CR-07 AI off for one person | 20a and 20b (9) |
| FR-VLT-06 photo of a prescription (C) | 20c, last (28) |
| FR-AIP-07 one switch each | 20a (8, 10); the helper's own switches WP-21 |
| Screens | DC-05 on the booking page (20a), AD-31 (20a), DC-08 (20b), DC-06 (20c). DA-13, 16, 19, 22 are the app (WP-34), same API |

## What stands today and is used again

| Part | Where | Note |
|---|---|---|
| All nine tables of the two AIs | `2026_12_14_001500_create_ai_tables.php`, models and factories in `app/Modules/AI` | no Action, no route, no page. Holes found: "Database first" |
| Three vendor rows, check that a setting names a living one | `AiVendorSeeder`, `AI/Settings/AdapterIsActiveVendor` | `fake` active; the two others off |
| All switches, bands, budget, stop count | `settings-catalogue.php` l. 1266 to 1465 and 1712 to 1736 | defined, read by nobody yet |
| Eight rights `ai.*` | `permission-matrix.php` l. 882 to 929 | used as they are |
| May the AI listen to this person | `Accounts\Actions\Consent\AiListeningStatus::allowed`, event `AiListeningChanged` | the one answer, asked again and again |
| The doctor's own yes | `Doctors\Support\DoctorConsentStatus::isCurrent` | asked too (RT-13) |
| Form and voice note, page of the doctor's booking | `Booking\Actions\Intake\ReadIntake`, `Actions\Console\ShowDoctorBooking` | the brief goes on this page |
| A locked container beside us | service and network `pdf` in `infra/local/compose.yaml`, `Core/Documents/GotenbergPdfMaker` | the pattern for service `ai` |
| Queues, sealed jobs, errors without values, checks between settings, legal holds, health lines | `Core/Queues/QueueName`, `ErrorText`, `CrossSettingCheck`, `Accounts\Support\LegalHolds`, `Core/Health` | |
| Practice mode | `Core\Sample\SampleMode` | the lock of the practice AI |
| Not there | `services/ai`; notes and work page (WP-19a); recordings (WP-16b); prescription page (WP-17a) | |

## Database first

### 020000_extend_ai_tables (20a, lead)

| Table | What changes | Guard, and why |
|---|---|---|
| `ai_vendors` | `terms_ref` (which contract) | an outside company is never active without it; key and kind of a row never change (else a company could be renamed "our own") |
| `ai_jobs` | `capability` (closed list, the switch it hangs on), `prompt_version`, `input_hash`, `cost_usd_micros` bigint, `latency_ms`, `runs`; kinds `transcribe_track` and `evaluation` | **an outside company gets kind `evaluation` only, held by a trigger**, also when a job is handed over later; `error` takes a code of small letters only, so no words of a patient can stand there; a finished job never changes, a running one never goes back; subject needed |
| | UNIQUE (`subject_type`, `subject_id`, `kind`) WHERE queued or running | one open task for one thing |
| `ai_usage_days` NEW | PK (`day`, `capability`, `vendor_id`): jobs, failed, seconds, tokens in and out, cost, all bigint or integer | day of Dhaka; numbers only, no person; stays when the jobs are gone |
| `ai_drafts` | `for_doctor_id` (needed for the four kinds about a consult), `input_hash`, `words_deleted_at`; `content_enc` may be empty exactly when the words were deleted | UNIQUE (`consult_id`, `kind`) WHERE ready; words are never changed, only deleted |
| `ai_draft_items` | `structured_enc`, `flags` (`no_source`, `not_in_list`, `not_allowed`, `warning`, `missing_part`), `source_type` + `source_id` (for the brief: form field, voice note, record), `decided_at` | **no source and no mark `no_source` is refused by a CHECK** (FR-AID-06, T40) |
| `ai_draft_diffs` | `diff` (open text today, with health words in it) goes, `diff_enc` comes, may be emptied | spec/07 6.3 asks for locked words; the table is empty |
| `transcript_segments` | `origin` (`live`, `after_call`), `recording_track_id`; UNIQUE (`call_participant_id`, `origin`, `seq`) | today a live line and a later line with the same number would refuse each other |

**Way back:** `down()` refuses with a sentence while a job, a draft or a line of text exists, because words would be lost. Up, down and up again were run.

### 020020_ai_live_and_evaluation (20c)

`ai_live_sessions` (consult, state, started, ended, last sign of life; UNIQUE one living per consult), `ai_evaluations` (vendor and model per capability, version of the set, state, numbers as jsonb, never a sentence, who started it), kinds of `ai_live_prompts` become those of spec/07 section 5 (`ask_about`, `red_flag`, `rule_conflict`, `checklist`).

### The real questions and their index

| | Question | Index |
|---|---|---|
| Q1 | the drafts of this consult | `ai_drafts_consult_kind_index` (there) |
| Q2 | the text of this consult in order | `transcript_segments_consult_start_index` (there) |
| Q3 | open tasks for the watchman | `ai_jobs_open_index` (there) |
| Q4 | is one open for this thing | NEW `ai_jobs_one_open_unique` |
| Q5 | words that are too old | NEW `ai_drafts_words_due_index` (only rows with words); NEW BRIN on `transcript_segments.created_at` |
| Q6 | cost of today, of a month | primary key of `ai_usage_days` |

## Decisions

### The service (20a)

1. **It knows nothing and reaches nobody.** NEW service `ai` in `infra/local/compose.yaml`, network `ai` with `internal: true`; only `horizon` stands in it too. No port, not root, read-only, no rights, limits on memory, processor and processes, as `pdf`. No key to PostgreSQL, Valkey, the store or LiveKit. Rooms and recorder stay with PHP (CR-16-05). This narrows spec/01 l. 123 ("S3, read audio").
2. **We bring the sound, it does not fetch it.** The recordings are sealed by us (plan-16, 27 and 28), so the service could not read them anyway. PHP opens one piece of five minutes and sends it. Nothing is written to a disk there. The sound is freed when its task ends, the answer when our server has stored it and sends DELETE; each has a timer of its own (2 and 10 minutes), so nothing stays because nobody calls. One account holds every byte, from the first piece of an upload to the end of its task.
3. **Three calls, no call back.**
   - `PUT /v1/sounds/{job}` raw bytes, at most 8 MB, counted while they come in
   - `POST /v1/jobs` JSON: id (ours), kind, adapter, prompt version, language, inputs. Same id again = same task. It waits up to 10 seconds, else says 202
   - `GET /v1/jobs/{id}`, `DELETE /v1/jobs/{id}`, `GET /health`

   The worker of 202 does not wait: the job goes back into the queue (`release`) and asks again after 2, 4, 8, at most 15 seconds. 404 means "started anew": the task is sent once more. **The `/internal/ai` doors of spec/05 are not built in 20a and 20b:** no door is safer than a guarded one. Only the live text (24) needs one.
   - Signed as spec/05 1.2 says: HMAC-SHA256 over version, method, path, time and the hash of the body, 60 seconds (5 ahead), two secrets, one for each direction; the answer is signed over its job id too. A signed call that is sent twice does nothing new while the task is there, because the id is the same. **After a DELETE that alone would not hold** (found in the review of 29 Dec): an old POST or PUT would bring the deleted task back and "AI off" would not stand. So a deleted id is remembered, the id alone, for 120 seconds, longer than any old call can matter: 5 ahead, 60 of the signature, 20 for the whole body, 35 to spare. The signature must still be good at the last byte of the body; a slower one gets 408. A call with a deleted id gets 410. A restart forgets that list, so nothing is taken whose time is not more than 5 seconds after the beginning of the service. **A 401 or 408 is therefore never the end of a task:** our server signs anew and tries again.
   - **Without TLS only on one machine.** Both stand in one private Docker network. The day the service moves to another machine, TLS with a checked certificate becomes compulsory, before the first task goes there: the signature proves who speaks, it hides nothing. This line belongs into the runbook of the release too.
   - `openapi.yaml` in `services/ai` is the contract; both sides test against it (`scripts/ai-contract.py` copies it to the PHP tests). The pages with the documentation are off (`openapi_url=None`, FastAPI docs).
4. **An adapter is one class with one contract** (spec/07 section 3): hear, write, read a picture. The language adapter must answer in a given JSON form; anything else is a failure. `ContractTests` runs the same tests for every adapter that exists.
5. **The practice AI (`fake`).** For a talk it picks one of the practice scripts by the id of the consult, so the same consult always gives the same text. It can also be slow, silent, wrong or half finished, but only in the test image.
   - The scripts lie in `services/ai/practice/`: 6 for the start, 30 for the evaluation. Medicines in them come from our sample list ("Sample ..."), every script carries "practice, not medical advice". The medical lead reads them before anybody measures with them.
   - **Lock:** a class `MayAnswer` lets `fake` answer only when `APP_ENV` is local or testing AND sample mode is on. Otherwise the task ends `unavailable`. On the page every line of it stands under "Practice text, not from this call" / "অনুশীলনের লেখা, এই কলের কথা নয়".
6. **No real person's data goes to a company. Five locks, each one alone is enough:** no class for an outside company is written in this package; the container has no way out; an outside row cannot be active without its contract; the database gives such a row evaluation tasks only; and those tasks hold clips made for it, never a call, also not a call on a sample login (the voice in it is real). Opening this later takes a migration, a network rule, a contract and the owner's word.
7. **What is in a task:** kind, age band, sex, language, medicines, and the text or the sound. Never name, phone, NID, address or our ids of persons as fields (T39). Said honestly: people say their names aloud, so sound and text are health data of a known person (RT-12).

### Tasks (20a)

8. **`AskAi` is the one door for other modules:** (kind, subject, inputs reader). Before a row is written it asks, in this order: switch on, this person's yes, the doctor's yes, `MayAnswer`, budget, stop count. A "no" writes a job with the reason and calls nobody.
9. **The yes is asked three times:** when the task is made, when it is sent, and when the answer is stored. Patient: `consults.ai_listening_allowed` AND `AiListeningStatus::allowed` now. Doctor: `DoctorConsentStatus`. Invited people ticked the call terms, which name the AI (RT-13).
   - **"AI off" during a consult or before it is closed:** open tasks end `switched_off`, drafts that are not yet taken and the text of this consult are deleted at once, the service gets a DELETE. The doctor sees "AI off for this patient". Closed consults keep theirs until the normal end (CR-07: from now on). Both orders were raced (R1, R2).
10. **Stop at faults and at cost.** `ai.breaker_failures` failures in one minute close a capability for `ai.breaker_open_seconds`, then one task tries. The count lies in the cache; if the cache is lost it starts at zero. Budget: `ai.daily_budget_usd_micros` against `ai_usage_days` before each task; what already runs may go over by as many tasks as there are workers. The office gets one notice a day.

### Before the call (20a)

11. **The voice note first, then the brief.** `SummariseVoiceNote` (hear, then 3 lines at most) when the note is saved. `MakeBrief` runs `ai.brief_minutes_before` (60) before the start, at once for a later booking and for the instant line when a doctor has said yes.
12. **The brief sees with the eyes of this doctor.** It reads only through what `ShowDoctorBooking`, and later `ReadPatientHistory` (WP-19, 6), show this doctor. After a pass the new doctor sees nothing until the patient has agreed again (plan-19, consent holds): `BookingAccess::doctorMayRead` says no, so there is no brief either. `for_doctor_id` is written. When the booking goes to another doctor, the old brief is thrown away and a new one made.
    - **A line is shown only while its source may still be read:** when the page opens, each source is asked again; a paper that was hidden or taken back in the meantime takes its line along.
    - A line that names no source is never shown.
    - **What the patient takes back is deleted, not only hidden** (30 Dec): a recording deleted or made anew, or an answer emptied, takes every draft made from it along, in the request of the patient; until that is done no line of it is shown. Nothing waits for a new brief. An answer that was only changed stays until the new brief is there.
    - **The recording has its own switch and stop:** closed, its lines are neither shown nor given to a brief, also in a brief that has them already. The brief switched off and the summary on: the summary is shown alone.
    - The form was changed afterwards (`input_hash` differs): a new brief, and until then "The form was changed after this summary".
13. 5 to 8 lines, each with its source. The patient's own words stay one tap away. No diagnosis, no advice: the form of the answer has no field for it.

### After the call (20b)

14. **One task for each piece of sound** (plan-16, 23). The track says who speaks, so nobody has to guess. A piece starts when it is sealed. Pieces overlap by seconds: a line whose middle lies in the part that the piece before covers is dropped. Number of a line = piece x 10,000 + place. A second try of a piece replaces its lines in one transaction.
15. **When all pieces are heard, the drafts start.** Whoever stores a piece takes the consult row (`updated_at = updated_at`) and then counts the open ones, so of two last pieces exactly one starts the drafts. `AiWatchman`, every minute, finds what fell between: a lost worker, a piece that never came (after 15 minutes the drafts are made without it, with the mark `missing_part` and "4 minutes of the talk are missing").
16. No recording (mode `off`, FL-09): "This call was not recorded, so there is no draft."
17. **Three drafts, three tasks:** note (four parts), prescription lines and tests, advice in Bangla. One can fail and the others stand. Sources come back as line numbers; our server turns them into ids, and **a number that does not exist in this consult becomes `no_source`**, never an error that is passed over.
    - "How sure" is a word, high, medium or low, from `ai.confidence_bands`, never a percentage.
    - Beside it the list "Not heard in the call": allergies, medicines taken now, pregnancy (only where it can be), follow-up.
18. **A medicine is matched, never guessed.** The heard name must be exactly a name on our active list (`SearchMedicines`, WP-17). Otherwise the line says "heard: ..., not on the list" and the doctor searches. Dose, times and days are filled in only when they were said; else the field is empty. `CheckPrescription` marks a forbidden medicine before the doctor sees the line, and such a line cannot be taken.
19. **Taking.** Note and advice: line by line or a whole part. **Medicines: one by one, there is no "take all".** "Take" fills the form in the page; the doctor's own save goes through the notes door of WP-19 (its decision 9, with ETag) and `SaveDraft` (WP-17) with `ai_draft_id`, and is checked as if typed. This package never calls either of them (plan-17, 19 and l. 562).
20. **New draft:** at most `ai.max_new_drafts` (3) for a consult, not after closing, because the notes are locked then (plan-19, 9). The old one is `discarded`, lines already taken stay in the doctor's form. An answer for a consult that is closed is thrown away.
21. **What the doctor changed** is counted when note, prescription or consult is finished (events of WP-17 and 19): kept, changed, removed, added, with before and after locked. The page for the medical lead shows numbers only and the sentence "A high number of taken lines can also mean a tired doctor" (spec/07 6.3).
22. **The patient never sees a draft, the text of the call or a hint:** no route of `/app`, no notice, no export holds them. A test searches the bytes.
23. **The end of old words.** `EndOldAiWords`, every night, 5,000 rows at a time, asks `LegalHolds` and open complaints first: text of calls and words of drafts after `retention.transcripts.years` (1), `diff_enc` with them; the rows of drafts stay empty, because signed notes and prescriptions point at them; jobs after `retention.ai_jobs.days`, unless something still points at them. (spec/02 says "health records" for drafts, spec/03, 07 and 08 say one year: one year.)
24. **The office and the words of a call (31 Dec, after a security check).** A lead who was the doctor, the patient, their family or in the room is refused before anything is read (`OwnConsults`, as at the recording); the refusal is written down without the typed reason. The text of a call is as sensitive as its recording. So a reason alone opens the drafts, without the sentences they come from. The sentences and the whole text open by exactly the rule of the recording, asked of the one class that decides it (`MayWatch::opensTalk`): with a named open case of this consult that this reader works on, a quality review handed out to them, a complaint they handle, or an open incident. An incident they wrote down themselves opens nothing. A request of the patient to watch again opens nothing for the office. A consent taken back in the call shuts it. Case, id and reason stand in the audit line.

### During the call (20c)

24. **A listener of our own,** a second container of the same image, in the networks `calls` and `ai-live`. It joins with a token from `ListenerToken::for(consult)` (WP-16: hidden, hears, sends nothing) through the package `livekit` (`Room.connect`, `auto_subscribe=False`, `AudioStream` at 16 kHz), not through the agents framework: that one wants the secret of the call server. One door, `POST /internal/ai/consults/{consult}/lines`, signed, answered on the private network only; it stores nothing for a consult without a living `ai_live_sessions` row. Lines go to `private-consults.{id}.doctor` and nowhere else; LiveKit's own text channel is not used (T21).
25. **Hints** (off): danger words and rules come from our own code first; one hint a minute at most (`ai.prompt_min_gap_seconds`).
26. **`self_hosted`:** a second adapter that talks to a model on a machine of ours; tested against a small stand-in. Which model: the blind test.
27. **Evaluation** (spec/07 section 10): the office starts it, the numbers are stored. A real vendor can be switched on only with a passed run of the same model and prompt version.
28. **Photo of a prescription:** off (`vault.ocr`). The patient checks each line before it is saved (`RecordObservations`, plan-18 l. 700).

## Routes: who may call each one (deny by default)

| Route | Right and rule | Input | Limit | Leaves |
|---|---|---|---|---|
| GET `/console/bookings/{booking}` (there) | as today; the part `ai` only with `ai.consult_aids.read`, own consult | none | `api` | access log as today |
| GET `/console/consults/{consult}/work/ai` (20b) | `ai.consult_aids.read`, doctor of the consult | none | `api` | access log |
| GET `.../ai/transcript` | same | cursor, 100 lines | `api` | access log |
| POST `.../ai/items/{item}/decision` | `ai.drafts.edit`, own consult, not signed | `kept`, `edited`, `removed`; item version | 120 a minute | row |
| POST `.../ai/drafts/{kind}/again` | same | idempotency key | 3 for a consult | audit |
| GET `/admin/ai` (AD-31) | `ai.switches.change` or `ai.usage.read` | month | `api` | nothing |
| (none) a switch of the AI | Changed while building (30 Dec 2026): there is no second way to write a setting. The page `/admin/ai` leads to `/admin/settings/{key}` (WP-09), whose PUT already asks for the right of that very key (medical lead: clinical keys only; vendor and money: admin), the reason, the version and the fresh second step | there | there | history of settings, audit |
| POST `/admin/ai/test` | `ai.switches.change` and `settings.edit` (admin) | nothing | 6 an hour | job, audit; no person's data: a fixed sentence of ours |
| GET `/admin/ai/changes` (20b) | `ai.draft_diffs.read` | month, doctor | `api` | audit |
| POST `/admin/consults/{consult}/ai` (20b) | `ai.consult_aids.read`, medical lead, never a consult of their own side (decision 24) | written reason, 10 letters (in the body: it may name an illness); with an open case also what was said | 30 an hour | access log, and our own log with the reason; a refusal too |
| POST `/admin/ai/evaluations`, GET `.../{id}` (20c) | `ai.evaluation.run` | set version | 6 a day | audit |

The API under `/api/v1` has the names of spec/05 M12, same Actions. Somebody else's consult, one that does not exist and one of a colleague are the same 404.

## Pages and their states

| Page | Full | Other states |
|---|---|---|
| Brief on the booking page | lines with source, violet AI label | being made; form changed since; AI off for this patient; AI unavailable, with the form below as always; practice text |
| Proposals beside note and prescription (`kit/ai/proposals`) | lines, how sure, source, take, change, throw away | still being written ("You can start by hand"); part missing; one of three failed; not recorded; off; unavailable; signed (read only) |
| Text of the call | speaker, time, line; a tap opens the recording there | empty, loading, failed, deleted after one year |
| Office, "AI" | switches with their meaning in one sentence, who answers now, state, cost of today and the month in taka (`ai.usd_to_bdt_rate`) | service away; budget reached; everything practice |

Drafts that arrive while the doctor writes never move the page: a line "3 proposals are ready" appears, the doctor opens them. Bangla and English, from 360 px, keyboard, screen reader words for "how sure".

## Races and lock order

Order: consult, then job, then draft, then items, then usage row. Nobody waits for the service while holding a lock.

| | Two things at once | What happens |
|---|---|---|
| R1, R2 | an answer is stored, the patient says "AI off" | whoever comes second sees the first; no words are left either way (tried) |
| R3 | two workers begin the same task | one row (tried) |
| R4 | 40 answers count into one day | 40 (tried) |
| R5 | the last two pieces are stored | one start of the drafts (15) |
| R6 | doctor signs, a new draft arrives | consult row first: too late, thrown away |
| R7 | doctor changes to another one, brief is stored | `for_doctor_id` against the consult's doctor under the lock: thrown away |
| R8 | two windows decide the same line | item version: the second gets the fresh one shown |
| R9 | switch off, task under way | the answer is not stored |

## Settings

Used as they are: `doctor.brief`, `doctor.voice_note_summary`, `doctor.drafts`, `doctor.live_transcript`, `doctor.live_prompts`, `vault.ocr`, `ai.adapter.*`, `ai.breaker_failures`, `ai.confidence_bands`, `ai.daily_budget_usd_micros`, `ai.usd_to_bdt_rate`, `ai.live_batch_ms`, `ai.prompt_min_gap_seconds`, `retention.transcripts.years`, `retention.ai_jobs.days`.

NEW: `ai.brief_minutes_before` 60 (5 to 1440), `ai.max_new_drafts` 3 (0 to 10), `ai.breaker_open_seconds` 60 (10 to 3600), `ai.answer_seconds` {"write":60,"hear":300} (5 to 600), `ai.missing_piece_minutes` 15 (5 to 120). All numbers are our guesses.
NEW check: `ai.vendor_mode` is the ceiling, `ai.adapter.*` choose below it; with `fake` as the ceiling no adapter may name anything else. (Two settings for one thing today.)
Environment, not settings: address, two secrets, number of workers. `setup-local.ps1` makes the secrets.

## When we grow

| | Now | 10 times | 100 times |
|---|---|---|---|
| Tasks | queue `ai`, 2 workers; no worker waits for an answer | `AI_WORKERS` higher; second container (each keeps its own open tasks: a 404 sends a task again, so nothing is lost, some is paid twice) | open tasks in a Valkey of the service |
| Text of calls (spec/02 section 19) | 7 million lines a year | 73 million: old ones leave by BRIN in small steps (2 million rows, 1 GB: 5,000 found in 7 ms) | closed consults' text into the store as files |
| Cost page | one row a day and capability | same | same |
| Machine | none, the practice AI needs nothing | own model: a machine with a graphics card, about 10 to 20 calls live (spec/01 l. 410) | several; live only where the switch is on |

**Changeable:** another AI = one class, one row, a passed evaluation. Another prompt = a new version number, stored with each draft. Another kind of draft = a kind in two CHECKs and one form.

## Security

| Threat | Guard | Test |
|---|---|---|
| T38 words in the call that give the AI orders ("write 100 tablets") | the service can do nothing, only answer in a form; the doctor takes lines one by one; the rule check stands behind | `OrdersInTheTalkTest` |
| T39 health data leaves the country | 6 | `NoWayOutTest`: from inside the container every outside address and our own database fail |
| T40 an invented finding | 17, 18, CHECK | `SourceTest` |
| T41 AI away stops care | nothing waits | `AwayTest`: service stopped, consult is signed |
| T42 reached from outside | no port, signed | `SignatureTest`: wrong, old, other path, other body, other job's answer |
| T21 the patient reads the doctor's text | 22, 24 | `NothingForThePatientTest` |
| Practice text in a real record | 5 | `PracticeLockTest`: production, sample mode off |
| Words in logs | logs hold ids, codes and times; jobs with words are sealed (`ShouldBeEncrypted`) or carry ids only; Python logs no body | `NoWordsInLogsTest`, both sides |
| A hostile sound file | decoded only inside the locked container, time and size limits | `BadSoundTest` |

**Person data map** (`person-data-map.php`):
- `ai_drafts.person_id`: `implemented` true, erase `keep_until_retention:retention.transcripts.years` (today it names the setting of the jobs, 5 years: wrong). Section `AiDraftsSection`.
- Text of calls and drafts hang on the consult. At an erasure they are deleted at once, unless a legal hold or an open complaint stands: they are helpers, the signed record stays.
- Export: neither. The export says "Machine-written notes for the doctor exist for N consults"; the signed record is in it. A request for the text goes to the office. On the lawyer's list.

## Groups and files

| Group | Files | Database |
|---|---|---|
| **Lead, first (20a)** | 020000, `services/ai/openapi.yaml`, `Modules/AI/{Contracts,Support/MayAnswer,Actions/AskAi}`, `QueueName` (`ai`), `horizon.php`, `compose.yaml`, settings, rights, `person-data-map.php`, spec/02, 05, 07, 08 texts for the yardsticks, step "Python" in `scripts/check.ps1` and CI | `dorodi_test_wp20a_lead` |
| A service | `services/ai/{app,practice,tests}/`, `Dockerfile` (pinned by digest, packages locked with hashes). No PHP | none |
| B talk and tasks | `AI/Client/*`, `AI/Jobs/{RunAiJob,AiWatchman}`, `AI/Support/{Signature,Breaker,Budget,Usage}`, `Core/Health/Checks/AiServiceCheck` | `..._b` |
| C brief | `AI/Actions/Brief/*`, `AI/Jobs/{SummariseVoiceNote,MakeBrief}`, part `ai` of `ShowDoctorBooking`, `pages/console/bookings/parts.tsx`, `kit/ai/{label,source}` | `..._c` |
| D office | `AI/Http/Admin/*`, `pages/admin/ai/*` | `..._d` |
| E text of the call (20b) | `AI/Actions/Transcript/*`, `AI/Jobs/HearPieceJob` | `dorodi_test_wp20b_e` |
| F drafts (20b) | `AI/Actions/Drafts/*`, `kit/ai/proposals`, `pages/console/consults/ai/*` in the closed place that WP-19 leaves on its page | `..._f` |
| G changes and end (20b) | `AI/Actions/Changes/*`, `AI/Jobs/EndOldAiWords`, `AI/DataRights/*`, medical lead's pages | `..._g` |
| H live, I own machine and evaluation, J photo (20c) | `services/ai/live/`, `AI/Live/*`; `services/ai/app/adapters/self_hosted.py`, `AI/Evaluation/*`; `AI/Ocr/*` | one each |

A to D work side by side against `openapi.yaml`; B has a stand-in of the service, A has recorded calls of B. Order: lead, A to D, stitching with the real container, then 20b.

**Tools:** Python runs only in Docker, as PHP does. Python 3.14 slim, FastAPI, uvicorn, pydantic, pytest, ruff, mypy strict. build-readiness pins FastAPI 0.165.2; PyPI shows 0.170.2 today. The builder takes the newest on the first day and pins it exactly.

## Proof

| What | Test |
|---|---|
| The same contract for every adapter; wrong JSON, slow, silent, half | `services/ai/tests/contract` |
| Every guard of 020000 with raw SQL; up, down, up; down with rows refuses | `Wp20SchemaTest` |
| Three times asked: switch, patient, doctor, each at each of the three moments | `ConsentGateTest` |
| R1 to R9 with two real connections, at both levels | `AiRacesTest` |
| 202, 404, started anew, killed worker, answer after the end | `RunAiJobTest` |
| Brief: other doctor, hidden paper, form changed, instant line | `BriefTest` |
| Overlap, second try, missing piece, two last pieces | `TranscriptTest` |
| Unknown source, unknown medicine, forbidden medicine, dose not said | `DraftTest` |
| Old words go, held ones stay, signed notes still open | `EndOldAiWordsTest` |
| Queries counted: page of the drafts with 5 and with 500 lines | `QueryCountTest` |
| In the browser: whole way with the practice AI, bn and en, 360 px, night; service stopped in the middle | `ai.browser.test.tsx` and one served run |

## Needed from others (the lead carries these lines there)

- **WP-16b:** an event when a piece of sound is sealed, with track, piece and beginning on the clock of the recording; a reader that gives its open bytes to a job. Its interface list has the map from track to person already.
- **WP-17a:** `SaveDraft` takes `ai_draft_id`; `CheckPrescription` for one proposed line without writing.
- **WP-19a:** its PUT `.../notes` takes an optional `ai_draft_id` (only a draft of the same consult; the column and its foreign key exist). Its plan does not name this yet: one field. It tells us "consult closed" through WP-17's event. The place for our proposals on its page stands there closed.
- **WP-21:** gets `AskAi`, `MayAnswer`, the service and the kind `triage`. **WP-25:** `EndOldAiWords` is ours; it gets the health line.

## Defaults taken (no question is open)

1. The patient does not get the machine-written text of the call. It holds errors and other people's words. The recording stays open to them as WP-16 says.
2. "AI off" during a consult deletes what is not yet taken at once, not after a year.
3. Drafts start by themselves after each call; the switch `doctor.drafts` turns them off.
4. A real AI later: sound first on a machine of our own, text second (C-19).

## What needs the owner (nothing of it stops this build)

- Before any real AI: which company or machine, a contract (no keeping, no training, region, deletion), the price, a key that you type in yourself.
- People who play the practice calls and agree in writing. **Their voices are real,** so they are for the evaluation only.
- Medical lead: practice scripts, the words of "Not heard in the call", the bands of "how sure".
- Lawyer: is one tick at sign-up enough for the AI (C-02), must the text be handed out on request.

## Tried (29 Dec 2026, own database from the structure of today, made-up rows, removed again)

SQL in `wp08-scratch/p2021`: up, down, up of 020000. Refused as wished: outside company with an ordinary task, a task handed over to it, switching it on without a contract, a second open task, words in `error`, a change to a finished job, a draft without doctor, a second ready draft, other words in a draft, a line without source and mark. Passed: evaluation task, deleting words. Races R1 to R4 as in the table.
**Not tried:** the container, any speech or language model, the length of a task, sound from a real call, LiveKit's Python package against our server.

## Own review as an attacker (29 Dec 2026)

| # | Finding | Weight | Taken in |
|---|---|---|---|
| 1 | The practice AI would answer on a real website: invented medicines beside a real patient | BLOCKER | 5, lock and test |
| 2 | An outside row can be renamed "self_hosted" and gets real calls | HIGH | guard, found in the trial |
| 3 | A test call on a sample login carries a real voice | HIGH | 6: evaluation clips only |
| 4 | The brief is made with papers that the patient hides an hour later | HIGH | 12: sources asked again |
| 5 | The booking goes to another doctor, who reads a brief made for the first | HIGH | 12, R7 |
| 6 | "AI off" while an answer is on its way: text appears afterwards | HIGH | 9, R1, R2 |
| 7 | `ai_draft_diffs.diff` stores health words in the open | HIGH | 020000 |
| 8 | A model repeats the patient's sentence in its error text, and it lands in `ai_jobs.error` and the logs | MEDIUM | CHECK on `error`, own codes |
| 9 | Two last pieces each think the other is open: drafts never start | MEDIUM | 15, watchman |
| 10 | "Take all" for medicines: a tired doctor signs what was never said | MEDIUM | 19 |
| 11 | A near name is taken for the medicine | MEDIUM | 18, exact only |
| 12 | Drafts cannot be deleted: signed notes point at them | MEDIUM | 23, words go, row stays |
| 13 | A callback door into our server is one more way in | MEDIUM | 3, none in 20a and 20b |
| 14 | Workers stand still for minutes while the AI thinks | MEDIUM | 3, back into the queue |
| 15 | Live and later lines refuse each other by number | LOW | `origin` |
| 16 | Drafts jump into the page while the doctor types | LOW | a line, not a jump |
