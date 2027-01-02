# Verify: WP-16a, the video and sound call

- Reads `plan-WP-16.md`. This is the call itself: the room, the gate, the ring, the breaks, the end, the two pages. Recording is 16b, watching 16c. What stands beside the call (messages, papers, guests, numbers, the office pages, my data) is built by group D on top of this and adds its own part here.
- Branch `wp/16-calls`, built 28 to 30 Dec 2026. PHP ran only in one-off containers on databases whose names begin with `dorodi_test_wp16a`; the call server was a container of its own (LiveKit 1.14.1).
- Logs are named without their folder and beginning: `H:/WORK/AZMION/wp08-scratch/out/W16-<name>.txt`.

## What was checked

### The doctor who was given the care of their patient after the payment (30 Dec, branch `wp/16-own-doctor`)

plan-WP-12 decision 50, "Every end" row 4b. Every test was seen red first (`own1`, `ownr1`; the gate `own4`, `ownr4`).

| What | Test | Proof |
|---|---|---|
| No place, whoever asks: the patient, the doctor, the doctor with the login of a caregiver; also for a child, and when the doctor is the patient | `OwnDoctorCallTest` | called off, 100 % owed back as `call_not_started`, the refund asked for once, the time free |
| No "Start" while both wait in the room | same | the room is closed, both are out, the pages are told |
| The care is given after "Start": the look in the background does not open the gate | same, `Wp16OwnDoctorRaceTest` | without the question in `OpenGate` the gate opened |
| A call that has begun goes on, also after a break | same | nothing is owed back |
| One sentence for both sides, without a reason | same | the office reads `own_doctor` in the audit log (`call.called_off`) |
| "A doctor now" | same | the place in the line ends, the seat is free, all back; `GiveConsultDoctor` refuses such a doctor by whatever way |
| The care is accepted in the same second, by the real accept: a place, "Start", the gate, the offer of the line | `Wp16OwnDoctorRaceTest`, both levels | whoever waits reads what the first one wrote. `AcceptOffer` holds the person first since then |

### After WP-12b came in, and the repair of the locked row

| What | Result | Commit | Log |
|---|---|---|---|
| a patient of the line in a call; the right asked again behind the lock | 24 passed | `21f6110bd` | `line3` |
| the same tests before the repair | every one about the lock red | `3927238a4` | `line2` (cut off by the time limit after this file; no result for the files behind it) |
| races of the call, of the line and of the no-show, both isolation levels, with the real no-show | 112 passed | `6613e6f8e` or later, same code | `races8` |
| the same races before the repair | "Start" and "a place" against "taken back" red at READ COMMITTED. At REPEATABLE READ the database refuses the late write by itself | `3927238a4` | `races7` |
| the real call server: tokens of somebody taken out, also one that was never used; what our class asks of it | 4 passed; 9 passed | `633ccca7e`; `21f6110bd` | `removed6`; `removed4` (`removed5` had 2 failures because the call server gave no answer while the journey was starting on this PC) |
| types and lint of the pages | 0 errors | `734ef956a` | `js7` |
| Larastan, Pint, types, lint, build | clean | `734ef956a` | GitHub, run 52675195367 |
| another doctor takes over; the line in a call; the tables of the call | 82 passed (before the change 4 of the 5 new ones red) | `d9a4e9bb3` | `taken2`, `taken-red` |
| Larastan on this PC | 0 findings | `d9a4e9bb3` | `stan5` |
| the journey with two browsers from the line | all steps, on its first run | `734ef956a`, the page part of `4a0f8429f` half inside | `build10`, `journey-line1` |

The merge had broken two things without a word, both repaired: the doctor's page of the call did not load the words its menu needs, and the test of the live line did not know the pages of a call.

**The journey from the line:** the patient waits, the duty doctor switches on and says yes, both pages lead into the call. Inside after 1949 ms (patient) and 1373 ms (doctor); nothing of the other for three seconds before "Start"; after it sound within 2048 ms and picture within 2167 ms; "End" on both sides, the doctor back at the desk and free, the waiting page says that it is over.

**The whole set runs on GitHub.** The first run (`734ef956a`) was red for four things of ours, all repaired: a raw colour behind the picture of a paper, the page for a call code missing in the list of pages that show the notice about recovery codes, and two tests that did not know the door of the call server and the new words about consent.

### The first join, before WP-12b came in

Counted from the logs. The commit is the one the run copied; what changed after it is named.

| What | Result | Commit | Log |
|---|---|---|---|
| the call: gate, presence, every end, hook, queues, locks | 59 passed; 39 passed, 3 skipped | `ffb0732be` | `calls8a`, `calls8b` |
| the 3 skipped ones, with the real call server: a token of somebody taken out opens nothing any more | 3 passed | `ffb0732be` | `removed3` |
| chat, bell, tokens, routes, texts, consent texts, all invitations and papers | 153 passed, 1 failed (the page of the code was not in the build yet) | `61c49f343` | `calls9` |
| invitations, papers, call pages, strangers at every door, SMS texts, on the new build | 94 passed | `ffb0732be` | `pages1` |
| races of the call, the chat, the papers and the invitations at both isolation levels, schema, index use, settings | 672 passed | `61c49f343` | `races6` |
| neighbours in Booking, Accounts, Vault, my data | 187 passed; 323 passed | `ffb0732be` | `near3a`, `near3b` |
| Architecture | 108 passed | `61c49f343` | `arch2` |
| Larastan, the whole app | 0 findings (6 at `61c49f343`, repaired) | `ffb0732be` | `stan3`, `stan4` |
| types of the pages | 0 errors | `61c49f343` | `js5` |
| lint and format of the call pages | clean (3 warnings at `61c49f343`, repaired) | `8bac903a7` | `js5`, by hand after it |
| unit tests of the call pages | 148 passed | `61c49f343` | `js5` |
| build and two browsers | all steps | `8bac903a7` | `build11`, `journey20` |

Between `61c49f343` and `ffb0732be` lie three lint comments, two lines about types and one query of a paper written another way; the tests of the papers ran after that. The whole suite was not run here: it belongs to the join. `near2a`, all Booking tests in two halves, was cut off by the time limit and is no result.

## Two browsers in one call

`scripts/call-journeys.sh`: a patient on a phone-sized page and a doctor on a wide one, made-up camera and microphone, a real call server, every step by a press of a button.

All steps passed in one run on `8bac903a7` (log `journey20`, exit 0), with the chat, the papers and the invitations on the pages. The live line is off in this journey: the pages ask every ten seconds.

| Step | What was seen |
|---|---|
| 1 | from the booking to the page of the call with one press, both |
| 2 | inside after "Join": patient 1377 ms, doctor 868 ms |
| 3 | for three seconds before "Start" not one packet of the other |
| 4 | after "Start" both hear each other within 1119 ms and see each other within 1225 ms |
| 5 | the page is loaded again: the patient is back in the call and hears |
| 5b | a message each way, and the doctor opens a paper of the patient while the sound goes on |
| 6 | 200 kbps down for a minute: 100 of 100 pieces of sound, no picture |
| 7 | ten times "Leave" and "Join": the first sound after 819 to 1214 ms, and the doctor hears the patient again |
| 8 | a second device stays out, takes the call over when asked, and the first one takes it back |
| 9 | "End": line, camera and microphone are off on both sides, the doctor answers the question, the call is over on both pages |
| 10 | no fault on either page (two harmless words of the call library are named in the script), no address asked but ours, the live line and the call server |

**One run before it failed at step 7** (`journey15`): one join of ten took 12.2 seconds. The practice server had stood still for some seconds (why is not proven; the PC carried other runs), so "Leave" was carried out after the patient had come back, and threw out the new connection. The page now waits for the answer to its "Leave", 5 seconds at most. The two runs after that repair needed 921 to 1687 ms.

**From "Start" to the first sound: what took so long, and what was changed.** The first journeys heard each other 5.2 to 7 seconds after "Start", 10 seconds after a reload. The goal is under 3 seconds.

| Cause | Change |
|---|---|
| the page waited for its own "I send now" to be answered before it listened, and asked again only then | the call server's word that sending is allowed makes the page ask at once; after a reload it listens as soon as it is in, because it knows the gate is open |
| answers of a slow line came back in another order, and the page threw good ones away | an answer is dropped only when a LATER one was taken before it |
| the practice server read every PHP file again for each question (an empty question cost about a second) | the journey runs the server as production does, with the code kept in memory; an empty question costs 0.2 to 0.5 seconds, and that is still in the numbers |

**What the journeys found, repaired with a test first:**

- Camera and microphone stayed on after the doctor had ended the call, also while the doctor still had to answer "was it enough?" (up to 15 minutes). They go off as soon as the room is closed.
- The way back into a broken call stopped when its own tries had used up the 12 places of a minute (`rate_limits.call_token`). It goes on by itself; only a press of a person is told to wait.
- Found while reading for WP-17, not by a journey: with the share 0 the answer "not enough" failed. It goes through and nothing is owed.

## Where we depart from the plan

| # | Plan | Built | Why |
|---|---|---|---|
| D1 | `call_sessions` without the name of the server | a column `node` | "the new start of one call server says nothing about the people on another" cannot be asked without it |
| D2 | `call_sessions.started_at` unused | the moment the doctor pressed "Start"; `created_at` is when the room was opened | one moment, one meaning |
| D3 | an end before the gate has a row of its own | `CallPresence` answers "the doctor was missing" | the no-show rule of WP-12b then does rows 1 and 3 alone, and there is one rule |
| D4 | `call_participants.device_session_id` a bare id | a foreign key (`ON DELETE SET NULL`) with an index | nothing points into the empty |
| D5 | one address for everybody on the patient's side | a guest has addresses without the person | the id of the person is none of a guest's business |
| D6 | `call_invites.invited_user_id` NOT NULL | may be empty, with a hash and the last three digits of the number | a number without an account gets a row too; else the page would say who has an account |
| D7 | an exception in `IdleTimeout` | none | the question without `X-Dorodi-Poll` counts as activity already |
| D8 | some writes answer with a visit | every write answers JSON | a visit would take the page and the room with it |
| D9 | the page asks every 10 seconds | every 1.5 seconds while only the last look before the gate is missing | seen with two browsers: up to 9 seconds of silence after "Start" |
| D10 | the journeys as `npx playwright test calls/...` | one script, `tests/site/call-journeys.mjs`, like the other journeys of the house | the tree has no Playwright test runner, only the library |
| D11 | who is there is written under the lock of the consult | as long as the call has not begun, under the lock of the booking too (plan decision 11, added 30 Dec) | race C13 without it (taken out of the look in a copy, log `lock-out`): at READ COMMITTED the doctor was seen and the no-show was written all the same; at REPEATABLE READ the database itself refuses the second one and it decides anew |
| D12 | decision 11 knows no doctor who is still in the call before | `unknown` up to grace + 15 minutes, and one neutral sentence for the patient | decided by main on 30 Dec; else the next booking would be ended, paid back and counted against the doctor |

## Threat model of 16a, with its tests

| Danger | What stops it | Test |
|---|---|---|
| A stranger in the room | a place belongs to one login; random rooms, new for each try; a removed person's tokens die, also the one LiveKit gave | `TokenTest`, `CallIdorTest`, `RemovedTest` (real server) |
| Somebody hears before both are there | nobody may send or hear before the gate; the page subscribes to nothing before it | `GateTest`; journeys step 3 |
| A faked notice of the call server | signature with the hash of the body, a token of a patient is no signature; a true one only starts a question | `HookTest`, `LiveKitServerTest` |
| A page that lies | rights in the token, names from our server, numbers without an effect on money | `TokenTest`, `GateTest` |
| A real patient before the recording exists | two locks: never under `APP_ENV=production`, never without sample mode; `calls.enabled` is off | `PracticeLockTest` |
| "Not there" because our side stood still | unknown is an answer of its own; nobody loses money on it | `PresenceTest`, `EveryEndTest` |
| Another doctor takes over, and the first one still reads (decision of 30 Dec: the next doctor sees the messages and papers, the first one nothing any more) | every page, list, link and write asks who the doctor is NOW; the open page of the first doctor shuts itself at the first "not found" and takes name, lines and papers off the screen, at once by the live line, else within ten seconds; after a pass the next doctor sees nothing before the patient's yes | `TakenOverTest` (also old links and the access log), `ChatTest`, `PapersTest`, `call.test.tsx`, `room-store.test.ts` |
| Two do one thing at the same time | the rows are locked in one order; the loser gets a clean answer | `Wp16RaceTest` C1 to C13, `Wp16LineRaceTest` |
| A no-show beside a call | seen, token and "I could not get in" take the booking first; the no-show of WP-12b judges under the same lock | `Wp16RaceTest` C13, with the real `CheckNoShows` |
| The doctor changes in the same second (found by the security check of `3c2161dd1`, it was real): doctor A is asked for the right, the patient goes back to the line, then A's write goes through | every write asks again behind its lock, on the locked row, and goes by the role found there | `LineCallTest` (one test for each write, the change put between question and lock), `Wp16LineRaceTest` ("Start" and "a place" against "taken back") |
| The first doctor leaves something behind: their "Start", their place, a token given a moment before | `GiveConsultDoctor` clears the start and the place, also when another doctor takes over directly; the look right after it, and every later look, makes the token worthless at the call server. While the gate is open or the call is held the doctor cannot change, neither by our code nor in the table | `LineCallTest`, `RemovedTest` (real server: a token that was given and never used) |
| A booking held by an empty room | only a call that really runs counts as "still busy", and never past grace + `noshow.doctor_busy_extra_minutes` | `PresenceTest`. Each part of the rule was taken out once in a copy (log `rule-out`): never busy, 3 tests red; no time limit, 3 red; a room without a patient counts, 1 red. The whole rule: green in `calls7` |
| The doctor of a consult reads the record of the patient | the right comes from the consult and goes with it: after a pass the new doctor reads nothing before a new yes; an item the patient hid stays hidden | `DoctorReadsVaultTest` |
| The camera on another page | `Permissions-Policy` gives the camera to the call pages alone; no other page of the app asks for it (checked by hand with git grep: only the microphone for the voice form, no `capture` field) | `CallPageTest` |
| Names on a locked screen | the SMS of a ring names nobody | `RingTest` |
| The secret of the call server | one class signs, in `Core/Crypto`; never in a page or a log | `tests/Architecture` |

### Which writes ask a second time

Asked on the locked row since the repair: "Start" (`StartCall`), a place and a token (`AskToken`), "End" (`EndCall::byDoctor`), the checklist (`TickPoint`), "Call again" (`CallAgain`), "was it enough" (`AnswerEnough`), "I could not get in" (`TellTried`), the bell and its repeat (`RingPatient`), the patient's answer to the bell (`AnswerRing`).

Did so before: messages (`WriteMessage`), papers (`KeepPaper`), invitations and taking them back (`InviteToCall`, `TakeBackInvitation`).

Need no second question: "Leave" touches only one's own place; "I send now" only starts a look at the call server; a guest's code locks the consult and asks for no role; pages, messages and papers that are only read ask at each request.

## Not checked

- Two browsers in a call that is called off because of the own doctor: only the server was tried.
- One stand-in in the races is left: closing for the doctor (C12), until WP-17 stands in the same tree.
- For the doctor of the consult there is no page yet with a LIST of the papers of the patient, and an emergency access is still refused by `PrivacyFilter` (both WP-19).

- Real phones, mobile networks, TURN, battery, a phone turned round, an ordinary call in the middle (list in the plan, "What only two real phones can show"). See FOR JOY.
- A guest with a code in a browser of their own, in the same call (the way of the code is tested on the server and as a page).
- Firefox and Safari. The two browsers were Chromium.
- The live line together with two browsers. The journey runs without it, so the pages ask every ten seconds. That an event is sent, that only those of the consult may listen, and that a page asks at once when one comes is tested on each side by itself.
- 20 rooms at the same time with real browsers.
- The new Bangla has not been read by a native reader.

## TO CONNECT

| With | What | Where |
|---|---|---|
| WP-17a | the real closing for the doctor in race C12 | `Wp16RaceTest` |
| WP-14 | the credit after a final consult | `Calls\Support\FinishConsult` |
| WP-19 | is the yes still good after a pass, is an offer open | `Booking\Support\ConsentHolds`, asked by the gate, "Start" and the token |
| WP-19 | a pass to another doctor MUST go through `GiveConsultDoctor`. `consults.doctor_id` follows the booking by itself, so a pass that writes the booking alone leaves the "Start" and the place of the first doctor standing | `Calls\Actions\GiveConsultDoctor` |
| WP-16b | the condition of the recorder in `OpenGate`; the two locks of `PracticeLock` go; consent by voice | |
| WP-24 | the way in of the health worker | `Calls\Support\MayEnter` |

## FOR JOY: the afternoon with two real phones

Everything is prepared in `H:/WORK/AZMION/wp08-scratch/w16/phones`. No patient data; it is a page of its own beside the app. The PC opens four ports in your WLAN only while the script runs.

1. Take an iPhone and an Android phone, both in the same WLAN as this PC, and charge them. A cheap phone with Android 10 comes third.
2. Find the address of the PC: `ipconfig`, the line "IPv4 Address" of the WLAN, for example 192.168.1.4.
3. In Git Bash: `sh H:/WORK/AZMION/wp08-scratch/w16/phones/phones.sh 192.168.1.4`. When Windows asks about node, allow private networks.
4. On each phone open `http://192.168.1.4:57899` and install the certificate it gives. iPhone: Settings, General, VPN and Device Management, install; then General, About, Certificate Trust Settings, switch it on. Android: Settings, Security, install a CA certificate.
5. Phone one opens `https://192.168.1.4:57898/?who=1`, phone two the same with `who=2`. Both press "Join". Hold them in two rooms, or they howl.
6. Talk for two minutes. Then turn one phone round, press "Turn camera", lock the screen for ten seconds, let an ordinary call come in, plug a headset in and out.
7. Switch one phone from WLAN off and on again. It should come back by itself within 20 seconds.
8. Press "Leave", then "Join, UDP shut" on both: does the talk still come about?
9. Leave both in the call for 15 minutes and note battery and warmth before and after.
10. Stop with Ctrl+C, take the certificate off the phones again, and tell Claude "phones done". The answers are in `phones.log` in the same folder.

Two different mobile networks and TURN need a server that the internet can reach; that part comes with the test server (WP-25).
