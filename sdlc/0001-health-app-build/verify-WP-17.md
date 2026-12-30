# Verify: WP-17 Prescriptions

- Change folder: `sdlc/0001-health-app-build/`. Reads plan-WP-17.md.
- This file holds part 17a (writing, checks, signing, closing). Part 17b stands at the end.
- Date: 30 Dec 2026. Branch `wp/17-prescriptions`, code as of a024d5840 (main b1c1f939d merged in); after it only tests and this page changed, and main c80c6f136 was merged in (5b6f06bbd). The whole test set runs on GitHub; its result is written in the pull request and not here.
- Everything below ran on the developer PC, PostgreSQL 18.7, in databases of its own. Each number stands with the commit it was seen on.

## After the first run on GitHub (e9ca9b8c5: nine tests in PHP and one of the pages red)

All ten were read one by one. No rule of the product was wrong; the tests named old lists, an old end of a call, or a menu without the contents of medicines. Beside them the finished call had no way to the writing page; it has one now.

| What | Result | Commit |
|---|---|---|
| Two connections at the same time: signing, the end of a call | 50 passed | a024d5840 |
| Types of the front end and of the browser tests, Larastan | no error | 1e9dd4a24 |
| The way a call ends, together with closing and its money | 48 passed | 421cdb34f |
| Signing | 20 passed | 292cf9f09 |
| What waits for the office after a call | 5 passed | 292cf9f09 |
| Rules of the database for signing and closing, saving a draft | 121 passed | 58ac609fb |
| The menu of each of the 14 sample logins | 1 passed; the rest of that file runs on GitHub | 58ac609fb |
| The files that the newer main and the branch both touched, with closing; types, Larastan | 143 passed; no error | 5b6f06bbd |
| The way from the call to the writing page | red without the code (2 in PHP, 1 on the page), green with it | 451cd9017, 1e9dd4a24 |

## On e9ca9b8c5

| What | Result |
|---|---|
| The files that main and the branch both touched, with signing and closing | 101 passed |
| Races on two connections, both orders, READ COMMITTED and REPEATABLE READ | 44 passed |
| Types of the front end, Larastan | no error |

## On a795da72d, the last commit before the merge

| What | Result |
|---|---|
| The module `tests/Feature/Prescriptions`, in two halves | 198 and 139 passed |
| Architecture, list of routes, list of permissions | 135 passed |
| Erasure and "my data" of accounts, booking, doctors, payments, health records | 134 passed; the one repaired erasure file 3 passed |
| Sample data: `DoctorsSampleTest`, all 13 cases, each seen green, in several runs | passed |
| Sample data: `SampleDataTest`, first three of six parts | 27 passed |

## Before that

| What | Commit | Result |
|---|---|---|
| Neighbours: booking, calls, core, notices, settings, support, pages | 98d543fd4 and later | green, after repairs that came out of them |
| The way back of both migrations and up again: the dump of the schema is the same | 077df206c | same |
| Browser journeys: written, a stop held, the line cut, signed once at 1440 px in English; the same at 390 px in Bangla; the supervisor reads on the console; the medical lead cancels; the doctor sees it | 6750a5464 | 5 of 5 ok |

## Guards taken out one by one

A guard is taken out of the code, its tests run, and they must turn red.

| List | Red | Commit |
|---|---|---|
| Medicines that are never given from a distance | 13 of 13 | f0bf9fa1e, ccb6f5b36 |
| Checks while writing and signing | all; one ("the rules are not asked") had no test at first, has one since cbe87a838 and is red | ccb6f5b36, 58ac609fb |
| Signing | all; two had no test at first, both have one now and are red | ccb6f5b36, c27040993 |
| Nightly check of the seals | 18 of 18 | ccb6f5b36 |
| Who may close for a doctor and read in the office | 11 of 11 | 394975626 |

## What the checks found and what became of it

- The supervisor is a doctor's account and had no door at all to close for a doctor or to read. It has one on the console now.
- Somebody of the office could have read a prescription of their own family. That is refused, also for former family and for people with a share that was not taken back.
- A double tap could sign twice after a fast answer in the browser. Repaired; the server refused the second one before that too.
- A time written through the query builder lost its microseconds, so two steps of the clean-up and of the list of unsigned prescriptions compared wrong times. Repaired.

## Not checked here

- `SampleDataTest` parts four to six and the other sample files: a time limit on this PC ended them, so they have no result. GitHub runs them.
- Real phones, Safari and Firefox, a screen reader, a slow real line.
- Real medicines. The lists hold 200 made-up brands, and no doctor has approved a rule yet. Signing is switched off for that reason.
- The Bangla has not been read by a native reader.

# Part 17b: the paper, the patient's side, the report after a consult

- Date: 30 Dec 2026. Branch `wp/17b-paper`, main a3a5b732a (with 17a) merged in at b644175e0. The whole test set runs on GitHub; its result is written in the pull request and not here.
- Same PC and databases as above. Each number stands with the commit it was seen on; a file that changed later ran again.

| What | Result | Commit |
|---|---|---|
| Paper, page behind the code, hidden medicines, changes nobody opened, bells, reports, copy of the data | 167 passed, 1 red (the index of the round for papers), repaired: see the next line | b3ce38de0 to a38d055ee |
| The paper, erasure, checks between settings, messages asked again | 186 passed, 1 red (nobody answered for the notices of a report), repaired; that file again: 43 passed | 5a9509a4b, d814b732b |
| Signing, the end of a call, drafts, unsigned, writing page, who may read, settings that nobody reads | 103 passed | b3ce38de0 to a38d055ee |
| Map of personal data, list of routes, SMS by notice, with the three files repaired above | 204 passed, 3 red, repaired | b3ce38de0 to a38d055ee |
| Health records and hidden things: the ten files about hiding, sharing, access and the timeline. The whole folder was cut by the time limit of this PC, nothing red until then; GitHub runs it | 324 passed | d814b732b |
| No word about health in a log, a job, a notice or an open table; signing | 22 passed | a38d055ee |
| Races on two connections: report, bell against cancel, private warning, signing | 61 passed | cd962d0d2 |
| Settings, map of personal data, columns against spec/02, routes, notices, what the office reads | 164 passed; 6 races red by a missing text in the test, green in the line above | 6a148bada |
| The pages of the patient's side in the browser tests of the components | 337 passed; the two files of the prescriptions and reports again: 21 passed | about 0e2ea3ca7; d814b732b |
| Larastan | no error | d814b732b |
| Types of the front end; no page changed after it | no error | b644175e0 |
| The way back of the migration and up again: the dump of the schema is the same | same, both ways | d814b732b |

## Seen red before it was green

| What | Red | Commit of the test |
|---|---|---|
| A report after a consult | 14 of 14 | f15fc15ca |
| A shared look opens nothing, a medicine shown to one doctor has no name in the record, no bell twice at one time | 21 | 5aaf2c3f7 |
| The copy of somebody's data, and the bells at a deletion | 4 | 2137e3aab |
| The audit log holds no reason; the patient's side counts as built | 3 | db78f80bd |

The guards of 17b were not taken out one by one as those of 17a were.

## What the checks of 17b found

- Signing beside a hidden medicine that nobody had shown to the doctor ended in an error page (500). Repaired in 8287fe921, before any push.
- The reason that a doctor types for a change or a cancel stood readable in the audit log, since 17a. The log now says only that one was given and for which version. Rows written before stay as they are, because the log can never be changed; so far those exist on practice machines only.
- The round that makes missing papers reads the longest untried first, and its index stood in another order. Repaired in the migration of 17b.
- Two notices built the word for "what this is about" from a constant, so the test that asks for an answer to each such word could not read it. The word is written out now; the answer was there all along.

## Not checked in 17b

- Browser journeys of 17b, real phones, a real printer, a real camera on the code of a paper.
- The Bangla has not been read by a native reader.
- The parts of the sample data with 17b: GitHub runs them.

## The second push of 17b (30 Dec 2026)

What it brings: the office's cancel asks for the role, the own side at that cancel is marked and told, a report that comes after the notice keeps its share, and the 15 red tests of round 52741682295.

| What | Result | Where and on which commit |
|---|---|---|
| All tests of the prescriptions, and the files that were red in the round | 1089 passed, 4 skipped, 7 red; the seven repaired, see below | GitHub, run 52794978849, 508d598b6 (main 3de7be01a is inside) |
| Style, Larastan, lint, format, types of the pages and of the browser tests | no error | the same run |
| The files with the seven, and every user of the changed test helper | 425 passed, none red; word files 8 of 8; the checks without an error | GitHub, run 52797055143, b5da4e66a |

**Seen red without the code.** The role check at the cancel and the readable audit line: 13 red, 3 green, on a4a5231d9 with the check taken out (`out/w17-red-role2.txt`).

**What the runs found.**

- A real fault: the marks in the audit line of a cancel (`own_side` and the others) were stored as a hash, so nobody could have read them. `PrescriptionVersion::auditFields()` names them now (f441eb79b).
- A real gap: the page of message texts had no name for the area of the prescriptions. It has one now (b5da4e66a).
- Five of the seven were faults of the tests: a login with the hash of a number and no number, an address without a sample for its language, and a refusal by the web server that does not run in tests.

**Seals.** Every read of a seal and of its two hashes goes through the cast `Bytea` of `PrescriptionVersion`, which reads with `Bytea::bytes()` since ae3026fc4 is inside. No other place of the module reads these columns raw.

**The other doors of the office, asked the same two questions (role, own side).**

| Door | Role | Own side |
|---|---|---|
| Look at a prescription (admin and console) | asked | not asked: number and state only |
| Read it (admin and console) | asked | refused, and the refusal is logged |
| Private warnings (admin) | medical lead only | refused, and the refusal is logged |
| Close for the doctor (admin and console) | asked | asked under the lock of the person |
| Cancel (admin) | medical lead only | allowed by decision 26, marked, and the other medical leads and the admins are told |
| Medicine contents and their questions | the key of the medicine rules | no data of a patient |
| Reports that wait, papers nobody opened, unsigned prescriptions of the office | no route yet; WP-24 must ask both | the same |
