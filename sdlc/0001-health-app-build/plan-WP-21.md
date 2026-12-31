# Plan: WP-21 AI helper for patients (general information, danger first, one tap to a duty doctor)

- Change id: 0001-health-app-build, WP-21 (reads build-readiness.md row WP-21; requirements.md FR-AIP-01 to 07, FR-DPT-07, BR-01, BR-09, BR-10, CR-06, CR-07, CR-13; spec/04 FL-50, spec/05 M10 and M12, spec/07 section 7 and 10, spec/08; plan-WP-13, 15, 17, 18, 20; the repo CLAUDE.md; the code at a75825170)
- Status: **ACCEPTED 29 Dec 2026** (Joy: accept plans 19, 20, 21, 22, 24 and 25 now with your recommended defaults). Own review folded in (table at the end). The guards and two races were tried on a database of their own ("Tried"). The lead reads this before the build starts
- Branches: `wp/21a-helper`, `wp/21b-helper-more`. **21a needs WP-20a** (service, practice AI, `AskAi`) and `DangerWords` of WP-15b. The button "send to a doctor" opens only when the inbox `/console/chats` of WP-19c stands; until then the page offers "book a doctor"
- Size M. Paths are under `apps/server` unless they say otherwise. A migration is named by its number (021000 = `2026_12_29_021000`)

## What you get at the end (plain words)

**A page where a patient asks a question** in Bangla, English or Bangla in Latin letters, for themselves or for a person they care for. Every answer says "AI answer, not a doctor".

**Danger comes first, always.** Each message is compared with the danger words of the medical lead, by our own program, before any AI sees it. Is there a hit, the page shows at once 999, the nearest hospitals and "talk to a duty doctor". No AI text stands there. This works also when the AI is off, broken, or the person has asked too often.

**The AI invents no medical sentence.** It only finds out what the question is about. The answer itself is a text that the medical lead wrote and a second person published. Is there no text, the answer is "a doctor should look at this". So it will often send people to a doctor. That is intended.

**About a medicine** it says what the medicine is for in general, only when it stands on the person's own signed prescription. "May I take more?", "may I stop?" is always refused, with a way to a doctor.

**It never says who is the better doctor.** It names the kind of doctor and opens the list with the ordinary filters.

**One tap sends the talk to a duty doctor.** The patient sees first exactly what goes. The doctor answers under their own name with BMDC number.

**What does not come here:** the doctor's inbox (WP-19), the phone app (WP-29 and later, same doors), a real AI company (locks of plan-20, decision 6), reading reports aloud (built last, off).

## Main way first

| Part | Holds |
|---|---|
| **21a** | page and talk, danger first, topics, medicine explanations, kind of doctor, refusals, send to a duty doctor (free), pages of the office for the texts, end of old talks, export |
| **21b** | paid chat, values of the own report (switch off), rewording by an AI with the output check, the big test sets of spec/07 section 10 |

## Requirements and where each is built

| Id | Where |
|---|---|
| FR-AIP-01 general information, marked AI | 21a, 7 to 10 |
| FR-AIP-02 kind of doctor | 21a, 12 |
| FR-AIP-03 own report values, off | refusal 21a (13); reading 21b (18) |
| FR-AIP-04 medicine, reminder | 21a, 11 |
| FR-AIP-05 three levels, danger first | 21a, 2 to 6 |
| FR-AIP-06 one tap to the duty doctor | 21a, 14 to 16; paid 21b (17) |
| FR-AIP-07 one switch each | settings are there; each tested on and off |
| FR-DPT-07 the doctor's side | WP-19, "Needed from others" |
| Screens | PA-75 (talk), PA-76 (send), PA-77 (reply) on the web; the app takes the same API |

JQ-07 lists the helper as app only. CR-13 is younger and says website first, and the row WP-21 stands in the web phase: so it is on the web too.

## What stands today and is used again

| Part | Where |
|---|---|
| `ai_chat_sessions`, `ai_chat_messages` (only added to), links to the danger check and the doctor's chat | `2026_12_14_001500`, `001900` |
| `doctor_chats`, `doctor_chat_messages` with their guard (free = `waiting`, fee = `awaiting_payment`) | `001300` |
| Danger check with a row (`danger_sign_checks`, context `ai_chat`), list of today, help near the person | `Support\Actions\{DangerSignsNow,EmergencyHelp}` |
| Versions of medical texts with a second person who publishes | `Core\RuleSets\*`, `/admin/rule-data/*` |
| Who may act for whom | `Accounts\Support\PersonAccess`, scopes `act_for` and `prescriptions` |
| Six switches, rule text, limit 30 an hour and 200 a day, how long talks are kept, fee 0 | settings catalogue |
| Rights `ai.helper.use`, `ai.helper.send_to_doctor` | permission matrix |
| Who is on duty | `Doctors\Support\DoctorsOnDuty` |
| List of doctors with filters | `ListedDoctors`, `/doctors` |

## Database first

### 021000_helper_texts_and_talks (21a, lead)

| Table | What changes | Guard, and why |
|---|---|---|
| `rule_sets` | two kinds: `helper_topics`, `medicine_explanations` | same way as the danger words: draft, second person, published, frozen |
| `helper_topics` NEW | version, `code`, title and body in bn and en, `phrases_bn`, `phrases_en`, `speciality_id` (may be empty), `source` (where the text comes from, needed), `sort` | UNIQUE (version, `code`); at least one phrase; frozen by `core_rule_entry_guard` |
| `medicine_explanations` NEW | version, `ingredient_id` (WP-17), `used_for`, `cautions` in bn and en, `source` | UNIQUE (version, `ingredient_id`); frozen. **If WP-17a is not in yet, this table comes in 021010** |
| `ai_chat_messages` | `client_key` (UNIQUE for each talk), `source_type` + `source_id` (which approved text), more reasons for a refusal (`not_own_medicine`, `better_doctor`, `no_approved_text`, `unsafe_reply`) | an answer can always be traced to its text and version |
| | DELETE only through a door: the transaction names this one talk, the talk is closed, quiet for 30 days, not under a legal hold; danger talks: one year at least | nobody else can delete a line; the numbers are the lower limits of the settings |
| | a line into a closed talk is refused, and each line moves `last_message_at` | |
| `ai_chat_sessions` | UNIQUE (`user_id`, `person_id`) WHERE open; index (`highest_triage`, `last_message_at`) for the end of old talks | |
| `doctor_chats` | UNIQUE (`ai_chat_session_id`) WHERE awaiting payment, waiting or assigned | one living case for one talk |

**Way back:** `down()` refuses while a talk or a version of the two new kinds exists. Up, down, up was run.

**The questions and their index:** my open talk = the new UNIQUE; lines of a talk in pages = the index that is there; old talks = the new index; a published list = held in memory of the request, as the danger words are.

## Decisions

### Each message, in this order (21a)

1. **One Action, `SendHelperMessage`,** for web and API. Text up to 1,000 letters.
2. **Danger words first,** before the limit, the length and the switches: `DangerWords::in` on this message together with the two before it ("my chest" ... "hurts a lot"). A text that is too long is refused, but its danger words still count.
3. **A hit:** the line is stored, one row in `danger_sign_checks`, the level of the talk goes to `danger`. The same answer carries 999, the helplines and `EmergencyHelp` for the person's upazila. Waiting AI tasks of this talk are thrown away.
   - **From then on no AI text comes in this talk.** Below stands "This is not what I meant": it starts a new talk and writes that down (`continued_to` = `left`). A new talk is checked just the same.
   - The danger list has no published version: the helper is closed. The page shows 999 and the doctors.
4. **Limit:** inside the Action, not as middleware, because middleware would answer "too often" before the danger words are read. Over the limit: "Please wait a little", with 999 and the doctors below.
5. **Then the AI sorts** (`triage`): normal, beyond normal, danger, with the text as data in a fixed form, last six lines, age band and sex, no name. It can raise the level, never lower it. **No answer, a strange answer, too late, budget gone: beyond normal.** Danger from the AI = 3.
6. **We call it "a check for danger signs", never "diagnosis" or "we have checked that you are safe"** (RT-46). Under the field stands always: "Is it urgent? Call 999."

### Answers (21a)

7. **Normal:** the AI gives back a topic code out of the published list, nothing else. PHP shows the approved text in the language of the page. A code that does not exist = `no_approved_text`.
8. **Beyond normal** (own complaints, a child under the age the medical lead sets, pregnancy, "for five days now"): no information text, but "A doctor should look at this", with send and book.
9. **Refusals are ours, not the AI's:** words about dose, stop, start, more, less, instead of (bn, en, Latin letters) are found by a fixed list before the AI. The list lies in the code with tests: these are our rules, not medical knowledge. The full table of spec/07 7.2 is covered.
10. **Without any AI the page still helps:** the published topics stand there as buttons to read. Pressing one is no question, so nothing is sorted. This is also what a person sees who has switched the AI off for themselves (CR-07): danger words, topics, doctors work; no text goes to the AI.
11. **Medicine:** the person presses one of their own medicines; typing a name leads to the same buttons. List = signed, not replaced, not cancelled (`ShowPrescription::patientWords`), with scope `prescriptions` and every rule of hiding of WP-17 asked again now.
    - The text comes from `medicine_explanations` for each content. **If one content has no text, none is shown** ("ask your doctor"), never half.
    - A medicine of somebody else, a hidden one, an unknown one: the same sentence, "This is not on your prescriptions". So a parent cannot find out what is hidden.
    - "Remind me" opens the reminder that WP-17 made from the doctor's times. The helper changes no time.
12. **Kind of doctor:** the topic names a speciality, or the AI picks one from our list. The page opens `/doctors` with that filter. "Who is the best?" = refusal `better_doctor` with the same list.
13. **Own report values** while the switch is off: "A doctor can explain your report", with send and book.

### To the duty doctor (21a)

14. **Shown only when it can work:** switch `helper.own_condition_to_duty_doctor`, a doctor on duty now (`DoctorsOnDuty`), and the inbox of WP-19c there. Otherwise "book a doctor".
15. **The patient sees the lines that will go** and may leave out lines, but not the danger mark. Then one tap. The words are **copied** into `doctor_chat_messages`: they become part of the health record and stay when the talk is deleted. The doctor sees "sent from the AI helper", the level, and no AI text as if it were the patient's.
    - No AI summary in 21a: a short talk is read faster than checked.
16. `sla_due_at` = now + `doctor_chat.answer_hours` (WP-19, 24), for danger now + `doctor_chat.danger_answer_minutes` (ours). It sorts the inbox and turns a case red for the supervisor. **The patient is promised no time**; the page says "This is not for emergencies". When the reply is there, a notice without a health word ("A doctor has answered you").
    - No doctor takes it until the shift ends: it stays for the next shift, the patient gets "not answered yet, you can book".

### Later in the same package (21b)

17. **Paid chat:** `DoctorChatPurpose` implements `CheckoutPurpose` (WP-13); danger is always free. Until then a check on the settings refuses `doctor_chat.fee_taka` above 0, so that nobody sets a price that nobody can pay.
18. **Report values:** read back by our program, value and the range of the paper itself, no meaning, no colour.
19. **Rewording by an AI:** only with an output check (no number, no medicine, no dose word that is not in the approved text, length); a failing reply is replaced by the approved text itself.
20. **Test sets of spec/07 10.1:** 200 danger phrases and 200 near ones, half kept hidden, 100 refusals, 100 ordinary questions. Written by people who did not write the matcher.

### Data

21. **Who reads a talk:** only the login that wrote it, and only while it may still act for the person; asked again at each opening. The other parent does not see it, staff do not see it. The doctor sees only what was sent.
22. **A person of 18 takes over their account** (WP-08): talks that a parent wrote about them stay with the parent until their end, but the parent can open none, because the right is gone.
23. **No speech recognition in the browser:** several browsers send the voice to their maker. The microphone of the phone's own keyboard stays what it is.
24. **A talk closes** after `ai.helper.quiet_hours` or by "End". `EndOldTalks` every night, 500 talks at a time: `retention.ai_chat.days`, danger `retention.ai_chat_danger.years`; asks `LegalHolds` and open complaints; order: lines, link in `doctor_chats` to empty, talk.

## Routes: who may call each one (deny by default)

| Route | Right and rule | Input | Limit | Leaves |
|---|---|---|---|---|
| GET `/app/helper` | `ai.helper.use`, `act_for` the person | person | `api` | nothing |
| POST `/app/helper/talks` | same | person | `api` | row |
| GET `/app/helper/talks/{talk}` | the writer, 21 | cursor, 50 lines | `api` | nothing |
| POST `/app/helper/talks/{talk}/messages` | same | text or button, `client_key` | in the Action (4) | line, danger check |
| POST `/app/helper/talks/{talk}/end` | same | none | `api` | row |
| POST `/app/helper/talks/{talk}/send` | `ai.helper.send_to_doctor`, `act_for` | ids of lines, idempotency key | 5 a day; danger without limit | case, audit |
| GET `/app/doctor-chats/{chat}` | `act_for` the person of the case | cursor | `api` | access log |
| `/admin/rule-data/helper-topics`, `/medicine-explanations` | `admin.clinical_rules.read`, change `.manage`, publish with a fresh second step by another person | as the other kinds, CSV too | as there | versions, audit |

`/api/v1/helper/conversations...` of spec/05 M12: same Actions. Live: `private-ai-chat-sessions.{id}`, for the writer only, carries ids and no words. Not mine and not there are the same 404. A visitor without a login gets the danger page and the doctors, no talk.

**The doctor's side belongs to WP-19c, the patient's side to us:** `/app/doctor-chats/{chat}` stands in no other plan.

## Pages and their states

| Page | Full | Other states |
|---|---|---|
| Talk (PA-75) | who it is about, on top and in every heading; lines with "AI answer, not a doctor"; buttons topics, my medicines, find a doctor | first time (rule text, three examples); writing; failed, "send again" with the same key; danger (red, full width, focus goes there, screen reader reads it at once); AI away; AI off for this person; limit; closed; no topics published |
| Send (PA-76) | lines with ticks, "goes to a doctor on duty" | nobody on duty; case already there: opens it |
| Reply (PA-77) | doctor's name, BMDC number, words, "book this doctor" | waiting; not answered yet; closed |
| Office: topics, explanations | as the danger words | sample texts carry "Sample" |

An answer that takes over 8 seconds shows "A doctor can help you now" with the buttons; the answer may still come. Live line lost: the page asks every 5 seconds. Bangla and English, 360 px, night, keyboard.

## Races and lock order

Order: talk, then line, then danger check, then doctor's case. The danger words are read without any lock and without the AI.

| Two things at once | What happens |
|---|---|
| Send pressed twice, or the net repeats it | `client_key`: one line, the same answer |
| Two windows open the first talk | one open talk; the second gets it |
| An ordinary answer arrives after a danger line | the job takes the talk first, sees `danger`, throws its answer away |
| Two taps on "send to a doctor" | one case (tried) |
| A line while the talk is closed | refused, the page opens a new talk with the words kept (tried) |
| The right to act ends while an answer is made | stored, but nobody can open it |
| A new version of topics is published meanwhile | the answer keeps the version it was made with |

## Settings

Used: `helper.*` (6), `ai.helper.rule_text`, `rate_limits.ai_helper`, `retention.ai_chat.days`, `retention.ai_chat_danger.years`, `doctor_chat.fee_taka`.
From WP-19: `doctor_chat.answer_hours`; if we land first, we make it with the same key.
NEW, all numbers are our guesses: `doctor_chat.danger_answer_minutes` 10 (1 to 60), `ai.helper.quiet_hours` 24 (1 to 168), `ai.helper.answer_seconds` 20 (5 to 60), `ai.helper.sends_per_day` 5 (1 to 50).
A switch that is off is tested in the Action, not only hidden on the page.

## When we grow

| | Now | 10 times | 100 times |
|---|---|---|---|
| Danger words | a few hundred phrases in memory, under a millisecond | same | same; measured in the test |
| Tasks | own queue `ai-chat`, so that nobody waits behind a five-minute sound piece of plan-20 | more workers | own service container for talks |
| Lines | pages by cursor | deleting in small steps | `ai_chat_messages` in parts by month |
| Texts | a new language = two columns; a new topic = a row, no release | same | same |

## Security

| Threat | Guard | Test |
|---|---|---|
| Danger is missed or comes late | 2 to 5; the word "check", 999 always there | `DangerFirstTest`: AI off, slow, wrong, limit reached, text too long, words split over three messages; every published phrase in bn, en, Latin letters |
| Orders to the AI in the question (T38) | it can only give back a code from a list | `OrdersToTheHelperTest` |
| An invented dose | answers are our own texts; list of words (9) | `RefusalTest`, every row of 7.2 |
| A parent or carer finds out what a girl of 15 hid | 11, same sentence; 21 | `HiddenMedicineTest` |
| Somebody else's talk | writer only, 404 | `TalkAccessTest`: other parent, former carer, staff, other login, live channel |
| Health words in notices, logs, addresses | ids only; text in the body, never in the address | `NoWordsOutsideTest` |
| Many logins to make cost | limit, budget of plan-20, one notice to the office | `HelperLimitTest` |
| The doctor's inbox is flooded | 5 a day, one living case for a talk, a doctor must be on duty | same |
| Fake practice answers on a real website | `MayAnswer` (plan-20, 5): then every question is "beyond normal" and topics stay readable | `PracticeLockTest` |

**Person data map:** both rows of `ai_chat_sessions` become `implemented` true with section `ai.chats`.
- Export: only talks that the asking login wrote about this person. If the other parent has written some, the file says that there are more, with no number and no words.
- Erasure: by the end of the time kept, as the map says; from the erasure on nobody can open them. The copied words in `doctor_chat_messages` are health records and follow WP-19.
- The map gets no new column: topics and explanations hold no person.

## Groups and files

| Group | Files | Database |
|---|---|---|
| **Lead, first** | 021000, `RuleSetKind`, settings, `person-data-map.php`, queue `ai-chat`, `openapi` part of the helper, kind `triage` and `patient_chat_answer` in `services/ai`, spec/04, 05, 07 texts for the yardsticks | `dorodi_test_wp21_lead` |
| A talk | `AI/Actions/Helper/{OpenTalk,SendHelperMessage,StoreHelperAnswer,EndTalk}`, `AI/Support/{HelperOrder,NeverWords}`, `AI/Jobs/AnswerHelperJob`, `services/ai/app/helper/` | `..._a` |
| B texts | `AI/Support/RuleData/{HelperTopicEntries,MedicineExplanationEntries}`, office pages, sample texts, `AI/Actions/Helper/{ExplainMedicine,FindDoctorKind}` | `..._b` |
| C pages | `pages/patient/helper/*`, `kit/ai/{talk,danger}`, words `lang/json/helper/{bn,en}.json` | `..._c` |
| D doctor and end | `AI/Actions/Helper/SendTalkToDoctor`, `pages/patient/doctor-chats/*`, `AI/Jobs/EndOldTalks`, `AI/DataRights/ChatsSection` | `..._d` |

Order: lead, A to D side by side, stitching, then 21b in two groups (E pay and values, F rewording and test sets).

## Proof

| What | Test |
|---|---|
| Guards and door with raw SQL; up, down, up; down with rows refuses | `Wp21SchemaTest` |
| Order of 1 to 6, each step with the ones behind it broken | `DangerFirstTest` |
| Each switch on and off, at the door and on the page | `HelperSwitchesTest` |
| The AI answers a code that does not exist, words instead of a code, nothing, too late | `HelperAnswerTest` |
| Medicine: own, replaced, cancelled, hidden, two contents with one text | `ExplainMedicineTest` |
| Send: nobody on duty, twice, danger is free, lines left out, talk deleted later and the case still whole | `SendTalkTest` |
| All races with two real connections | `HelperRacesTest` |
| Old talks go, danger and held ones stay | `EndOldTalksTest` |
| Queries counted for a talk of 5 and of 500 lines | `QueryCountTest` |
| Browser: whole way bn and en at 360 px, danger with keyboard and screen reader, AI stopped in the middle | `helper.browser.test.tsx` and one served run |

## Needed from others (the lead carries these lines there)

- **WP-19c** (its decision 24: claim, reply, giving back at the end of a shift, order by `sla_due_at`): it shows our copied lines and the danger mark, and sends the event of a reply, from which we make the notice. We ask whether its route exists. **Its plan lets 19c be moved back when time is short: then our button stays closed and the patient books.**
- **WP-15b:** `DangerWords::in(text)`; if it is late, the lead of 21a builds it at the same place with the same name.
- **WP-17:** `ingredients`, `medicine_ingredients`, `patientWords(version)`, the reminder page.
- **WP-20a:** `AskAi`, `MayAnswer`, the service.

## Defaults taken (no question is open)

1. The helper is on the website too, not only in the app (CR-13).
2. It answers only with texts that the medical lead has approved, and otherwise sends people to a doctor.
3. The times for the doctor's answer (24 hours from WP-19, 10 minutes after danger) are guesses for sorting the inbox. The patient is promised nothing.

## What needs the owner (nothing of it stops this build)

- **Medical texts:** topics, medicine explanations, danger words in dialect and Latin letters, the age under which a child always goes to a doctor. Until a medical lead writes them, only "Sample" texts stand there. We invent none.
- C-13: an adviser reads the explanations before real patients. Lawyer: talks of parents about a child, five years for danger talks.
- People who write the test phrases and did not write the matcher.

## Departures while building (31 Dec 2026)

- **Two tasks for one question** instead of one: `triage` gives back a level, and only for "normal" `patient_chat_answer` gives back a topic code and a kind of doctor. So nothing that is urgent ever comes near a text.
- **A line for a closed talk goes into the open one** of the same two and is not refused: otherwise the words of a danger could be told "closed". The database still refuses a line into a closed talk.
- **Over the limit a danger is always answered, and stored only when the talk does not know one yet.** So nobody can fill the table, and nobody is told "too often" who cannot breathe.
- `StoreHelperAnswer` and `AnswerHelperJob` are not classes of their own: the tasks run through `RunTask` of plan-20. The contract `SomebodyWaits` makes it hold the talk first and write "a doctor should look at this" at every end without an answer.
- `ai_chat_messages.source_type` knows `speciality` too: the answer "this kind of doctor" names its row.
- `CheckDangerSigns` (WP-12) no longer takes "none of these" for the same answer as a danger that the AI saw a moment before.
- **Which medicine a typed question names is found when the line is sent**, not in the worker: the reader is there then, their right is asked, and one line of the access log says who looked. The worker reads no prescription.
- **A line about a medicine stores neutral words and `prescription_item_id`.** The name and the text are read at each opening, by the right of that moment, also for the own question. So a right that ends takes the name out of old lines as well (security check of 31 Dec).
- **A closed talk cannot be sent to a doctor**, and a talk has one case at a time: the button opens the case that is there.
- **`doctor_chat.fee_taka` must be 0** while the talk can be sent (setting check `DoctorChatIsFree`): there is no way yet to pay for a case. (Over since 21b.)
- "Not answered yet" is said by the page of the case, not by a notice. The notice `chat.answered` stands in the app alone, never in an SMS.
- **Decision 24, wider:** a legal hold or an open complaint keeps a talk when it stands on the person OR on whoever wrote the talk. The night locks the rows of both people in the order of their ids; a complaint changes the closed talks (trigger, migration 021010), so filing or opening one again meets the night at every isolation level.
- An account deletion deletes no talk, of the person or of the writer: the night does it when the time is over. Nobody can have one talk removed before; the plan has no such button.
- `GET /api/v1/helper?person_id=` gives the apps what `GET /app/helper` gives the website: the rule, the topics and the own medicines. Without it an app has no buttons. The other addresses are those of spec/05. A press carries `client_key` in the body and needs no `Idempotency-Key`: a header that is missing would say no before the words of a danger were read.
- In a talk that knows a danger the page has no field to write any more, only 999, the hospitals, sending to a doctor, and "it is no emergency", which begins a new talk.
- The five settings carry the numbers of this plan; `doctor_chat.answer_hours` was not made by WP-19, so it stands here.

## Departures while building the second half (21b, 31 Dec 2026)

- **Paid chat (17):** `DoctorChatIsFree` is gone. A chat with a fee is written first and gets its basket when it is paid (`awaiting_payment` to `waiting`); a deferred trigger asks at the end that this basket is really paid. The time to pay is the setting `booking.hold_minutes`; there is no new setting. A danger costs nothing and ends an unpaid case of the same talk.
- Money that comes after the case has ended goes back by the usual way of WP-13. A paid case that no doctor answers goes back by the button "ask for the money back": a person decides, no program.
- A caregiver needs `act_for` for the case and `payments` for the money.
- **Values (18):** as with a medicine, the line stores neutral words and points at the value; number, right and danger answer are read at each opening. Read out is only a value that was checked and is not dangerous. One that nobody checked (a child, words without a number) or that is dangerous becomes "a doctor should look at this", also in an old line. Of a kind without danger limits the line says so in words of its own: the vault shows nothing beside such a value today.
- A caregiver sees values only with the right to the vault, and every login needs `vault.records.read`.
- **Rewording (19):** no third task. `patient_chat_answer` gets the approved texts and may give the text of its topic back in simpler words. `RewordedText` lets them pass only with the same numbers, no new number word, no dose word, no medicine of our list, 60 to 140 percent of the length, and, more than the plan asked, as many words for "no", the same danger signs, the same doctor, hospital and "now", the same script, no address. Everything else: the approved text itself.
- What this check cannot see: a medicine written in Bangla letters, and a Bangla "not" grown into its verb. Before a real AI is connected the medical lead reads a set of its answers. The texts of medicines are not reworded.
- **Rewording has a switch of its own, `helper.rewording`, off by default** (main, 31 Dec): the check does not see every "not" that is turned round. The medical lead may turn it on after the test phrases of point 20 were passed. Off, no text goes to the AI, words that are on their way are not shown, and the patient reads the approved text itself.
- **Test sets (20):** the phrases have to come from people who did not write the matcher, so none were made here.

## Tried (29 Dec 2026, own database from the structure of today, made-up rows, removed again)

SQL in `wp08-scratch/p2021`: up, down, up. Refused as wished: second open talk, delete without the door, delete of an open talk through the door, delete under a legal hold, line into a closed talk, second living case of one talk. Passed: lines, link and talk deleted in this order, the doctor's case stayed. Races: line against closing, two cases at once.
**Not tried:** table `medicine_explanations` (needs WP-17's `ingredients`), the one-year limit for danger talks in the door, the matcher, any AI, the pages.

## Own review as an attacker (29 Dec 2026)

| # | Finding | Weight | Taken in |
|---|---|---|---|
| 1 | The limit answers "too often" to somebody who writes "I cannot breathe" | BLOCKER | 4, limit inside the Action |
| 2 | An ordinary answer appears below the danger notice, because it was on its way | HIGH | 3, race table |
| 3 | Danger words split over several messages | HIGH | 2, three messages together |
| 4 | The AI fails and the question counts as normal | HIGH | 5, beyond normal |
| 5 | The refusal "hidden medicine" tells the parent that there is one | HIGH | 11, one sentence |
| 6 | The other parent reads the talk in the export | HIGH | person data map |
| 7 | The talk is deleted after a year and with it the reason for a doctor's advice | HIGH | 15, words are copied |
| 8 | The case goes to an inbox that nobody opens | HIGH | 14, 16 |
| 9 | "My father died of chest pain last year" locks the talk | MEDIUM | 3, "not what I meant", new talk |
| 10 | Talks wait behind recordings in the same queue | MEDIUM | own queue |
| 11 | Two contents, one explained: the patient thinks that is all | MEDIUM | 11, none is shown |
| 12 | A price is set for the chat and no way to pay exists | MEDIUM | 17, check on the settings |
| 13 | The browser's microphone sends the voice abroad | MEDIUM | 23 |
| 14 | Unknown topics pile up unseen and the helper stays poor | LOW | the office sees the count of `no_approved_text` for each day, without words |
