# Plan WP-26: the final test of the whole web part

**Status: written, waits for main's reading and then for the owner's word.**

Tier T2. Written 2 January 2027 on the code `e00c8e6ef` (wp/25c-server). Local only: nothing here deploys, pays, sends or opens anything to the world. Numbers in brackets are decisions of this plan.

Sources: `requirements.md`, `build-readiness.md` (WP-26: "every web flow on seed data in two browsers, full trace check, verifier, demo for Joy"), `spec/01` to `spec/06`, the plans and proofs of WP-07 to WP-25, main's list of open conditions, the code. Full table of every requirement: **`trace-WP-26.md`**.

## What you get

**You know what is not there.** A script reads all 244 requirements and says for each one where it is built and which test proves it, or "missing". It runs again at any time.

**The whole way was walked.** Nine journeys from the sign-up to the receipt, each with every role that takes part, in two browsers, and a third where it can.

**You know how many people the server carries,** how much memory each part takes, that a full copy comes back, and that no door stands open.

**Thirty minutes with you** at the end, in the order of a day in a clinic.

## 1. The trace: what is missing and what is only half

| Kind | Built | Half | Missing | Phone apps | To be measured here | Decision only | All |
|---|---|---|---|---|---|---|---|
| Functional (FR) | 148 | 9 | 11 | 6 | 0 | 0 | 174 |
| Business rules (BR) | 14 | 0 | 0 | 0 | 0 | 0 | 14 |
| Non-functional (NFR) | 6 | 2 | 0 | 0 | 4 | 0 | 12 |
| Change requests (CR) | 36 | 1 | 0 | 2 | 2 | 3 | 44 |

Web screens: 147 in the spec, 141 have a page, 1 of these is still a placeholder, 6 have none (WB-12, AD-50, AD-51, AD-54, AD-59, AD-60).

### Build now, before real patients

| What | Why it cannot wait | Where |
|---|---|---|
| **The first page after the sign-in** (FR-WEB-04, WB-17) is a building-site sign | The patient sees no consult, no way to book and no help in danger | runs already: `wp/26-home` |
| **Nobody is told when a service stops** (FR-FND-07, NFR-05, AD-59). 21 checks exist, but nothing asks them by itself. Promised as a part of 25a, never built; only backups and the AI report themselves | The call server dies at 3 in the morning and nobody knows until a patient complains | part 26g |
| **Packages with known holes.** Found 2 January: 37 notices in 12 PHP packages (among them uploads that can point at a file of the server, and a visitor who can choose his own address and so pass the rate limits), 9 in the JavaScript tools. And **nothing looks for this by itself**: neither our gate nor GitHub runs an audit. Which of them really reach us was not looked at one by one; renewing is quicker | Known holes are tried first | part 26a |
| **Switches that do nothing** (FR-CALL-12, FR-WEB-06, FR-ADM-02): `ai.indicator`, `low_data.video_off_by_default`, `consult.types`, `payments.gateway_fee_on_refund`, `support.first_reply_hours` | An admin changes one, sees "saved", and nothing happens. Connect the first two, take the other three off the page (4) | part 26h |
| **Virus scanner** (CR-22) | promised for uploads | runs already: `wp/25s-scanner` |

### Later, with your yes (questions 1 to 3)

| What | Weight | State | Proposal |
|---|---|---|---|
| Link to the shop, perk steps by that link, kinds of customers, tokens for shop purchases (FR-BNC-01, 02, 06, AD-54) | **Must** | Tokens, coupons and invites work. The link does not: the shop sends no data yet | release without it, build 14d when the shop can send |
| Nursing and physio, clinics list, follow-up in a clinic, packages, family and company plans, insurance claims (FR-SVC-04 to 08, FR-BKG-10, WB-12, AD-50, AD-51); paying the partners their share | Should / Could | Tables only | after the first real months, by what patients ask for. The share of partners before partner orders open |
| Live text during the call, hints to the doctor, reading papers, a real AI vendor (FR-AID-02, 03, 08, FR-VLT-06) | Must / Should / Could | The text comes minutes later from the recording. Behind the contract stands only the **practice AI** | 20c, when the vendor and the key are chosen. For real patients the code already refuses the practice AI (`MayAnswer`), so **they have no AI until then** (5) |

### Not needed for the web

- **bKash and Nagad directly** (FR-PAY-09, Could): both work through SSLCommerz. Only worth it when its fee hurts.
- **AD-60, page "sample data"**: two commands do it; no sample data on the real server.
- **Addresses for the phone apps** (FR-FND-13): the contract describes all 209 that stand. Calls, prescriptions, paying and the doctor's day have no address for an app yet. **First job of WP-27**: the phone apps cannot begin without it.

### How far the script can be trusted

It proves that a page or a class exists and that a test with cases exists. It does not prove that the test is good. Therefore it also looks for signs of its own: tables no code uses, settings nobody reads, pages that call themselves a placeholder, rows of the personal data map that are not built (6). The first and the third turn a wrong "built" into a fault; the others are listed for a person to read. The case names of 15 risky requirements were read by hand on 2 January; the others are read in part 26i. The first version of the map called the home page "built", because the page exists: the walk found it, not the script. So both are needed.

## 2. The journeys

Each one runs in Bangla at 360 px and in English at desktop width, with the strict page policy, and ends with the same four looks: what the database holds, what the person sees, what the audit trail says, no error on the page.

| No | Journey, roles | What must be true at the end | Today |
|---|---|---|---|
| J1 | **From the sign-up to the receipt.** Patient, doctor: phone and code, two ticks, doctor, time, form, pay at the practice bank, call, prescription, receipt, review | one booking, one payment, books balanced, prescription opens by its QR code, recording sealed | pieces exist (`site-journeys`, `call-journeys`, `rx-journeys`); the one line is **new** |
| J2 | **A doctor now.** Patient, doctor on duty, supervisor: line, offer, the first doctor lets it lapse, the second takes it | place in the line right on both sides, money back when nobody comes | half in `call-journeys`; money and lapse **new** |
| J3 | **The call itself.** Two browsers and a third device: silence before "Start", chat, paper, network gone for 15 seconds, second device, end | nobody heard anybody before the recorder ran; the recording has no hole; times of part 4 | `call-journeys`; break of the network and recording **new** |
| J4 | **A family.** Mother, grown son, caregiver, child: invite, hide one value, take a right back, a child turns 18 | the caregiver finds the hidden value at no door; the adult owns the record | **new** (the rules have 129 cases in six test files) |
| J5 | **Danger.** Patient types a danger sign; a dangerous value comes at night; duty doctor and supervisor | 999 stands on the page at once; the alert is answered or goes up on time; one SMS, not five | **new** |
| J6 | **Money back.** Patient cancels early, late, doctor does not come; finance sends it back, pays the doctor, compares with the bank | every taka is in the books once; finance cannot agree to its own request | **new**; stories of 10,000 prove the sums |
| J7 | **With a health worker.** Worker, patient without a phone of their own, doctor | consent by the patient's code; after the end the worker sees nothing | **new** (W26A walks it by hand) |
| J8 | **Lab and pharmacy.** Patient, doctor, two partners | a partner sees only its own order, and no illness | **new** |
| J9 | **Rights.** Patient asks for a copy, a correction, a deletion; staff and lead work on it | copy opens, deletion stops at a legal hold, is carried out on the day, and stays done after a restore (part 5) | **new** |

- **W26A** walks the same pages by hand now and writes what it finds; **W26R** repairs it. The journeys begin after the repairs: a script that fixes a fault in place is worth nothing.
- **Browsers (1):** today only Chromium stands on this PC and every walk starts Chromium by name. New: one word chooses the browser. Firefox runs all nine, the call with its own practice camera. WebKit runs everything but the call and the films: playwright itself says that what its WebKit can play differs between systems, and on Windows it is not Safari. **The call in Safari is shown on a real iPhone.** Installing Firefox and WebKit is one download on this PC, no new package.

## 3. Load

**How many:** `spec/01` chapter 12 speaks of 100 consults a day at the start, 1,000 at 10 times and about 150 calls at once at 100 times. One server is meant to carry the step at 10 times.

| | At the start | **Tested (10 times)** |
|---|---|---|
| Consults a day | 100 | 1,000 |
| Calls at the same time | 2 | **20** (150 : 10 = 15, and the spec says one call server carries about 20) |
| People with an open page | 20 | **200** (ASSUMPTION: ten for each call) |
| Pages and questions in a second | 1 | **20** (ASSUMPTION: 1,000 consults, 40 steps each, a fifth of it in one hour, doubled) |
| Bookings in one minute when times open | 5 | **50** |

- **Mix (2):** 60 % reading pages, 15 % search for a doctor, 10 % booking and paying, 10 % pages of a doctor and the duty desk, 5 % office lists, for 30 minutes, with 200,000 orders and 5,000 patients in the database. At the same time the reminders of one minute and the nightly backup.
- **Good enough:** the slowest 5 % of answers under 500 ms, no answer over 3 seconds, no error but the wanted ones (429, "time is taken"); joining a call under 5 seconds; sound without a hole; queue "critical" never older than 10 seconds; no part over 75 % of its memory; the processor under 70 %.
- **With what:** a small script of our own for the pages (Node, no new package); the test tool of the call server's maker (`lk load-test`) for the rooms, 20 rooms of two; on top **5 real calls** with recording, because the tool does not start our recorder.
- **On which machine (3):** the real server before it opens, with sample people, from a second computer. This PC cannot say it: it runs ten other things and had 4.5 GB free today. Here we only try the script with 2 calls and read the memory of each part at rest and under this small load.
- **Three loads exist already** and are run again by hand on that day: 50 bookings at one moment, 50 payments at one moment, 5,000 reminders in one minute.

**Memory for the size of the server.** Limits of today, added up: app 3, workers 4, database 4, call server 1, recorder 2.5, two film workers 2.5 each, store 1, cache 1, own account 1, others 3, together **25 GB**, and the scanner comes on top. A limit is not a use, but on 16 GB two films and a busy hour would meet. The table "at rest, under load, limit, new limit" for all 17 parts is the result of 26e.

## 4. The call and the live line

1. **From begin to end with the real recorder** on the release build: join, "Start", talk 3 minutes, end. Then: pieces sealed, clear files gone, film put together, medical lead plays it, the patient sees it only with a right, it ends after its time (moved clock).
2. **The time from "Start" until both hear each other,** 20 times on a quiet machine. Measured so far on a busy PC: 0.6 to 3.4 seconds before the recorder is asked, 0.9 for the recorder itself. **Good: half under 2 seconds, none over 5.** If not: the page asks the recorder as soon as both are in the room, not at the next look.
3. **A weak line:** the network of the call server slowed down to 64 kbps, 300 ms and 5 % loss: the picture goes, the voice stays. Network gone for 15 seconds: back within 20.
4. **Both ways through the wall:** once by UDP 7882, once with it shut, over 443.
5. **The live line** with the strict page policy in Chromium and Firefox: notice, place in the line and call state come without a reload; after 10 minutes of sleep the page catches up.
6. **Step for the owner, 20 minutes:** one iPhone with Safari and one cheap Android with Chrome on mobile data, on the real server with sample people (a phone gives its camera only to a page with a real certificate). Sheet with ten steps: open, sign in, camera yes, hear, screen off and on, a phone call comes in, switch to WLAN, send a photo, end, open the prescription.

## 5. Restore on a full copy

`infra/local/backup/try.sh` has proven the way with a small database. Here it goes once over everything: 5,000 patients, 200,000 orders, files, recordings, sealed papers.

1. Before the copy: a **child with something open** (a paid consult next week, a question to support) whose mother asked for deletion; after the copy: her deletion is carried out, also one single paper and one doctor application.
2. Destroy the database, restore, look at the door: it must stay **shut** until the deletions are done again.
3. What the mother's case does is known: the open thing of the child keeps the door shut. Follow the runbook word by word, as somebody who has never seen it. Each place where one has to guess is a fault of the runbook.
4. Good: nothing lost that is older than 5 minutes (the running log leaves at the latest every 5), door open again within **4 hours** (the goal of the runbook, never measured), every sealed paper still true, every deletion of before done again.
5. On the real server once more with sample data, with the copy of the **second machine**.

## 6. The look at the security

| What | How | Known today |
|---|---|---|
| **Who may call each route** | list of all routes against the 15 roles, written by a script: each role, each route, yes or no, compared with the matrix of `spec/03`; then 30 doors by hand with the login of somebody else | 1,356 routes, 836 of them write. 125 without a sign-in, all on the named list of `RouteCoverageTest`. 150 and more ask for a fresh PIN |
| **Rate limits** | every writing route has one, measured with the real proxy in front | only 6 without: 4 of the worker page (own gate), sign-out, file store |
| **The proxy** | a visitor sends a false address of his own, also twice; the limit must still count him | set by a name in the settings; the holes of 26a touch exactly this |
| **Headers and page policy** | every page kind, strict, with the live line, a film, a PDF, the bank | one week of "only tell" on the real server, then strict |
| **Files** | foreign id, old signed address, a PDF with active content, a picture that is a program, a film of 2,000 MB, a virus (test file) | built; the scanner is under way |
| **Secrets** | whole history of git with a search for keys; `check-server-env.py`; no value in logs, pages, answers | not run over the history yet |
| **Packages** | `composer audit`, `pnpm audit`, `pip-audit` in every gate and once a week | 37 and 9 notices; Python not looked at, the tool is not on this PC |
| **The database account** | the app signs in with an account that owns no table; guards cannot be stepped around | being built: `wp/25h-database` |
| **Closed parts** | `ai` and `pdf` cannot reach the server itself or the internet | test on the real server |
| **List of ASVS level 2** | line by line: met, not met, does not apply, with the proof | new: `security-WP-26.md` |

A fresh reader who built none of it does the 30 doors by hand.

## 7. Parts, order and who waits for whom

| Part | What | Needs first | Time |
|---|---|---|---|
| **26a** | Packages renewed, the three audits in the gate | nothing; **first of all** | half a day |
| **26h** | The switches that do nothing; 32 jobs that run every one to ten minutes keep their lock for a day after a crash: each gets a time of its own, with a test over the whole plan of jobs | nothing | half a day |
| **26g** | The watch: a look every minute, two reds in a row = alarm, all admins at once, the alarm phones for call server, database and web; page AD-59; `/up` for a watcher outside | words of the settings with 26h | 2 halves: machine, page |
| **26b-1** | Runner for two browsers, J1, J2 | the home page, first round of W26R | half a day |
| **26b-2** | J4, J5, J9 | 26b-1 | half a day |
| **26b-3** | J6, J7, J8 | 26b-1 | half a day |
| **26c** | The call (J3) and the live line, weak line, 20 times | 26a | half a day |
| **26d-1** | Routes against roles, limits, secrets, headers | 26a | half a day |
| **26d-2** | 30 doors by hand, files, list of ASVS | 26d-1, 25s, 25h | half a day |
| **26e** | Load: script and small run here; the whole run on the server | W26L (lists); then the server | half a day, half a day |
| **26f** | Restore on a full copy | 25h | half a day |
| **26i** | Trace once more, the rest of the case names read, fresh verifier, demo, `verify-WP-26.md` | all | half a day |

- **At the same time:** 26a, 26h and 26f; then 26g, 26b-1, 26c and 26d-1; then 26b-2, 26b-3, 26d-2. 26c and 26e never together: both measure.
- **One at a time on this PC:** anything with a build or the call server. Each part has its own database, its own port and its own folder.
- **Found faults** go to one list (`FINDINGS-W26A.md`, same letters A to D). A and B stop the release, C is repaired before the demo or named in it, D is written down.
- **Gate:** the whole suite once on the last commit, and 10,000 money stories of each kind (8 to 9 hours, at night).

## 8. The demo, 30 minutes

Sample people, practice bank, practice SMS. Main presses, the owner says where to look.

| Minute | Who | What |
|---|---|---|
| 0 to 3 | visitor | Website in Bangla on a phone, find a doctor, danger signs |
| 3 to 8 | new patient | Sign up, consent, book, pay, home page with the next consult |
| 8 to 11 | health worker | Helps a patient without a phone |
| 11 to 18 | patient and doctor | Form and brief, the call on two devices, a paper, prescription, signature |
| 18 to 21 | patient | Prescription with pictures, pharmacy, reminder, the daughter as caregiver |
| 21 to 24 | duty doctor | "A doctor now", a dangerous value at night |
| 24 to 27 | finance and admin | The money of this consult to the last taka, a refund, a setting changed live |
| 27 to 30 | admin | A service is stopped: who is told; the trace: what is not there |

## 9. Still open from all packages, and who closes it

**We, before real patients**
- Database: guards with a fixed search path, doors only for the owner, own count function, write rights of seed tables; list of signed papers in a store that cannot be changed (25h). Scanner (25s). Lists with a second sort, weight of the admin home (W26L). Walks and repairs (W26A, W26R). 200,000 orders with EXPLAIN (W26A).
- **Six rows of the personal data map are not built** (packages 1, plans 2, claims 1, uses 1, shop link 1). They belong to tables without a page. As long as these stay empty nobody is harmed; 26h adds a test that refuses a row there in real mode, so the rule "no open row" is kept (6).
- Real server, when it stands: trust in the proxy (one visitor = one address), PHP with dom, libxml, xmlreader and zip, worker for the queue `report-files`, seeder of rights (`foundation.retention.release`), own `intake` bucket, folders not shared between parts, firewall for `ai` and `pdf`, recorder, real names, film files as user 33, **one way back tried**. The list stands in `infra/server/runbooks/release.md`.
- A last notice that failed three times after a restore can be sent again by an admin: looked at in 26f.

**We, later:** sealing old data again after a new key and building the phone index anew (no command yet, runbook `lost-keys.md` says so); rules that come due after 2031; the rows of who opened a recording never end; free reasons in the audit trail of older packages; menu entry "Health videos" when videos are off; a film taken back keeps its files; the AI summary does not see a late piece; a Bangla name against a Latin brand; one shared question "is it my own side"; a notice to the doctor for a correction; TLS between app and AI on two machines.

**The owner:** questions 4 to 7; keys on paper and in a safe at two places; who pays coupons on partner orders; 15 minutes more for a late doctor; 300 codes a day for one network; notice before an old record ends (first in December 2031); health workers say when a patient is family; a native reader for the Bangla of "a doctor now" and the partner texts.

**The lawyer:** a deleted patient stands in sealed copies for up to 35 days and the privacy text says so; a recording whose consent was taken back in the call stays locked; a recording without consent is deleted also under a legal hold; papers sent in a call stay as long as the record; 5 years, children until 23; years of the misuse lines; who is told of a data breach and when.

**The accountant:** bank file with a total below zero; last payout under the smallest sum; tax on our share of partner orders; the books after 7 years; the share of a doctor who did not come.

**The medical lead:** unclear names in the narcotics law, ergometrine and pseudoephedrine, alcohol; "did you see the patient in person: no"; "Do not stop this medicine suddenly"; words on lab reports before `services.lab_reports_open`; test sentences before `helper.rewording`; a value outside the printed range is told without advice; kinds of incidents.

## 10. Decisions, risks, way back

| No | Decision | Why |
|---|---|---|
| 1 | Two whole browsers, WebKit for what it can, Safari by hand | the spec asks for four; Edge is Chromium |
| 2 | Load at 10 times, not 100 | 100 times needs more servers by the spec |
| 3 | The real load only on the real server | a number from this PC would be a wrong one |
| 4 | A setting nothing reads is not on the page; a test keeps it so | a switch without effect is a lie |
| 5 | The first release has no AI for real patients; its doors say so kindly and the entries in the menu go. One walk in real mode proves it | the refusal is built; that nobody then meets a dead button is not tried |
| 6 | Missing parts stay missing in the open: trace script in the gate (`--check`) | nobody forgets them |
| 7 | No new features in WP-26 but those of "build now" | else it never ends |

| Risk | What we do |
|---|---|
| Renewing 12 packages breaks something | 26a first, alone, whole suite; back = the old lock file |
| Walks turn red by chance and nobody believes them | three green runs in a row before a walk counts; no waiting by seconds |
| The PC is too slow for two browsers and a call | 26c alone in the heavy place, at night if needed |
| The server is not there in time | everything but the whole load, the phones and the second machine can be done without it |
| Too much is found | A and B only, the rest named in the demo |

**Way back:** 26a, 26g and 26h are ordinary changes with their own requests; only 26g may need a migration (additive, its tables `service_checks` stand already). Tests and papers can be taken back at any time. Nothing here touches real data.

## Known limits

- **Nothing seals old data again after a new `APP_KEY`, and nothing builds the index of the numbers anew after a new `BLIND_INDEX_KEY`** (main, 2 January 2027). A new `APP_KEY` stands in front of the old one and never replaces it (`infra/server/runbooks/lost-keys.md`). The command `keys:reseal` is planned and built after the release. A key that somebody saw is the emergency: then it is built first. Its plan also decides the door through the guards that refuse a changed sealed column (about 20 tables).

## Questions for the owner

1. **The link to the shop is a "Must" and is not there. Release without it?** Recommended: yes; 14d as soon as the shop can send its data.
2. **Nursing, clinics, packages, plans, insurance: later?** Recommended: yes, all of them, decided again after three months of real use.
3. **A real AI vendor and the live AI: later, and open without AI?** Recommended: yes. A consult works without it.
4. **Size of the server?** Recommended: 32 GB of memory and 8 cores; 16 GB is too tight. Final word after the load test.
5. **Three things outside the server: a second machine that fetches the copies, a store that cannot be changed for the list of signed papers, a watcher that looks from outside.** Recommended: all three before the first real patient; we bring the names and prices.
6. **Who are the three admins, and whose two phones ring at night?** Recommended: you and two people you trust; phones of two different people.
7. **Who answers for medicine and for the law?** Recommended: one doctor and one lawyer with a name before the first real patient; the lists above are ready for them.
