# AI module (M12)

Vendors, jobs, transcripts, drafts with items and diffs, live prompts, and the patient helper chat (spec/02 section 13). WP-05 built the tables and plain models, WP-20a the talk with the AI service, the summary of a recording, the brief before a consult and the page of the office. The drafts after a consult come with WP-20b, the live text with WP-20c, the helper of the patient with WP-21.

## What the database already enforces (WP-05)

- `ai_vendors.endpoint_env_key` must look like an env-variable name, so a pasted secret is refused. `capabilities` is a non-empty subset of `stt_batch`, `stt_live`, `llm`, `ocr`.
- A finished job (`succeeded`, `failed`, `unavailable`, `switched_off`) has `finished_at`.
- `transcript_segments` is not partitioned (RT-52). `(call_participant_id, origin, seq)` is the retry guard. The participant belongs to the session, and the session belongs to the consult (composite FKs).
- A draft is about its consult's own patient (composite FK). Brief, SOAP, prescription and care-plan drafts name their consult. A live prompt's job belongs to the same consult.
- `ai_chat_sessions.highest_triage` only rises. `ai_chat_messages` is append-only, and its references are RESTRICT, never SET NULL.

- Migration 2026_12_29_020000 (WP-20): a company outside is never active without its contract and gets evaluation clips only; one open job for one thing; `ai_jobs.error` is a code, never a sentence; the words of a draft are deleted, never changed; one ready draft for a consult and a kind; a line names its source or carries the mark `no_source`.

## How it works (WP-20a)

The rules are in `sdlc/0001-health-app-build/plan-WP-20.md`. Here is the one place for each thing.

- `Actions/AskAi`: the one door. It asks for the switch, the yes of the person, the yes of the doctor, whether this AI may answer at all, the money of today and the stop at faults, in this order. A no is written down with its reason and calls nobody. It never waits.
- `Contracts/AiWork`: one kind of work. A new one is a class in `Work/` with its `AiKind`, named in `AIServiceProvider`: what goes out, and how the answer is stored. Nothing else changes.
- `Actions/RunTask`: one step of a task. No row is held while the service is asked; the yes of everybody is asked once more while the answer is stored; the answer is stored first and the service forgets it afterwards.
- `Client/AiService`: the only class that talks to the service (`services/ai/openapi.yaml`). An answer that is not signed is not believed.
- `Support/MayListen`: who has to want it. `Support/MayAnswer`: THE LOCK OF THE PRACTICE AI, whose answers are made up: only local or testing, and only in sample mode.
- `Support/Breaker` and `Support/UsageDays`: the stop at faults and the money. `Support/BudgetNotice`: the office is told once a day.
- `Actions/Brief/PrepareVisit`: brings what the AI wrote before a visit up to date. It may be called for any reason and any number of times; `PrepareVisitJob` does it after every change (`Listeners/FollowTheVisit`), `DueBriefsJob` when the time has come.
- `Actions/Brief/ShowBrief`: what the doctor of the booking sees of it, asked anew at each opening. A line whose source may not be read now, or that names none, is not shown; of a draft made from something the patient took back, no line is. What the recording says has a switch and a stop of its own (`VisitReader::maySumUp`): closed, it is neither shown nor given to a brief, and with the brief switched off the summary may stand alone.
- `Actions/Brief/ThrowAwayOld`: what the patient took back (a recording deleted or made anew, an answer emptied) goes with every draft that was made from it, in the request of the patient, and does not wait for a new brief. A draft remembers what it was made from (`VisitReader::given`). It runs too when the years of the form are over (`VisitWordsPurged`).
- `Jobs/AiWatchman`: every minute, in the workers: takes up lost tasks, and leaves a mark when the service answered. Only the workers stand in the network of the service; the health check and the page of the office read the mark (`Core/Health/Checks/AiServiceCheck`).
- `Support/Drafts`: the only class that writes drafts and deletes their words. Call it with the consult held (`Calls/Actions/HoldConsultById`).
- `Actions/StopForPerson` and `Actions/StopForConsult`: the person said no, or the consent was taken back in the call; everything that nobody has taken yet goes at once, the text of the call too.
- `Actions/Transcript/HearPiece` and `Work/TrackWork` (WP-20b): each sealed piece of sound is written down once. The sound comes through `Calls/Support/OpenPiece` alone; a refusal there ends the task (`Contracts/SoundShut`). `Support/TalkText` is the only class that writes and deletes the text.
- `Work/ConsultDraftWork` with `Support/HeardMedicines`, `Support/SaidWords` and `Support/Forbidden` (WP-20b): the three drafts after a call. THE RULE OF PROOF: what the AI says it heard counts only when it stands in a cited line of this consult. "Said by the doctor" needs the name of the medicine in a line of the doctor's own track; a dose, a number of days or a date that stands in no cited line is not filled in; a medicine in a sentence that forbids or stops it is no line of a prescription (`not_to_take`). The speaker comes from the track, never from the model.
- `Actions/Drafts/*` and `Actions/Transcript/ShowTalk` (WP-20b): the proposals beside the note and the prescription, and the text of the call. Taking a line writes only the decision here; the words go through the doctor's own save.
- `Actions/Changes/*` (WP-20b): once a consult is closed, what the doctor made of the drafts is counted. Words sealed, numbers for the medical lead.
- `Actions/ShowAidsForOffice` (WP-20b): the medical lead reads the drafts of one consult with a written reason. It is a POST, because a reason may name an illness and an address is written down in many places.
- `Jobs/EndOldAiWordsJob` (WP-20b): the end of the words after `retention.transcripts.years`, and of old tasks.
- Lock order: consult, job, draft, items, usage.
- The helper (WP-21a): `Actions/Helper/SendHelperMessage` reads the words of a danger before everything else, before any limit and without any AI; `Http/Support/HelperInput` has no rule for that reason. `StartHelper` is the page before a line, `ShowTalk` the talk, `SendTalkToDoctor` copies own lines into a case of WP-19. The website and `/api/v1/helper` use the same Actions.
- **No line of a talk keeps words out of the health record.** Such words are stale the moment a right ends. A line stores neutral words and what it points at (`ai_chat_messages.prescription_item_id`); the name and the text are read at each reading through the door of the module that owns them, with the right of that moment (`Support/Helper/MedicineLines`, `Prescriptions/Reads/OwnMedicines`). That door writes the access log itself. The worker reads no prescription: which medicine a question names is found when it is sent.
- Tests: `tests/Support/AiServiceFake` is the service as its contract describes it. `AiServiceContainerTest` runs against the real container and says "not proven here" without it.

## For later work packages

- `AIServiceProvider` registers `Settings\AdapterIsActiveVendor` (an `ai.adapter.*` setting names an active `ai_vendors` row); `Database\Seeders\Core\AiVendorSeeder` writes `fake` (active), `self_hosted_stt` and `test_vendor`.
- No FK by design: `ai_jobs.subject_id`, `ai_draft_diffs.final_id` (polymorphic; the Action checks them).

- The FKs into this module from other modules are in migration 001900: `ai_chat_messages (doctor_chat_id, session_id)`, `consult_notes (ai_draft_id, consult_id)` (over `ai_drafts_id_consult_unique`), `prescription_versions.ai_draft_id` and `voice_notes.summary_draft_id`.
- Retention of the talks: `Jobs/EndOldTalksJob` every night, the only place that opens the door `dorodi.ai_chat_retention`. Whoever begins to need an old talk (a legal hold, a complaint) has to change a row that the night locks: the person, or the talk itself (migration 021010). A new reason to keep one belongs into `due()` AND needs such a meeting point with a race test (`EndOldTalksRacesTest`). Jobs named by drafts, prompts or messages cannot be deleted.
- Retention of the tasks: jobs named by drafts, prompts or messages cannot be deleted. `EndOldAiWordsJob` leaves those jobs; the drafts stay as empty rows.
- Nothing from a draft reaches the patient before a doctor signs (FR-AID-04). This is an access rule for WP-20.
