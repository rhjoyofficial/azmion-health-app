# Verify: WP-21a The AI helper for patients

- Reads `plan-WP-21.md` with its "Departures while building". This file speaks only of 21a on the branch `wp/21a-helper`. The paid chat, values of the own report and rewording by an AI are 21b and **not** in it.
- Everything ran with made-up people, the practice AI of WP-20a and "Sample" texts. **No real AI company and no real medical text was used.**
- PHP and the page tests ran on GitHub (`try.yml`), on databases that live as long as the run. Only the runs in the last table count as proof.

## Open before real people use it

| What | Why it is open | Who closes it |
|---|---|---|
| Topics, medicine explanations, danger words in dialect and Latin letters, the age under which a child always goes to a doctor | Only samples stand there. We invent none | medical lead |
| An adviser reads the explanations (C-13) | Not done | medical lead |
| Talks of parents about a child, five years for danger talks | Not looked at by a lawyer | owner and lawyer |
| Test phrases by people who did not write the matcher | Not written yet; the big test sets are 21b | owner |
| A real AI company | Closed by the locks of WP-20 | owner |
| The numbers of the five new settings | Our guesses | owner |

## What each rule is shown by

| The rule | Shown by |
|---|---|
| Danger words are compared by our own program before any AI, and the approved answer with 999 and the way to a doctor comes also when the AI is off, broken or slow, or the limit is reached | `DangerFirstTest`, `HelperLimitTest`, `HelperSwitchesTest` |
| An answer is an approved text or none; words or a code that does not exist from the AI, nothing at all, or an answer that is too late end at "a doctor should look at this" | `HelperAnswerTest`, `HelperTextsTest` |
| No diagnosis, no dose, no "may I stop" | `RefusalTest`, `ExplainMedicineTest` |
| A name and a text of a medicine stand in a line only while the reader may see the prescription at that moment | `ExplainMedicineTest`, "shows no name and no text of a medicine any more once the right to it has ended"; red first |
| Every reading of prescriptions for the helper goes through one door, `OwnMedicines`, and into the access log; hidden medicines look like none | `ExplainMedicineTest`, three tests; red first |
| Another patient, the other parent, the staff and a number that does not exist get the same 404, at every door | `TalkAccessTest`, `HelperDoorsTest`, `OfficeDoorsTest` |
| What goes to the doctor is shown before, nothing goes twice, the case stays whole when the talk goes | `SendTalkTest`, `EndOldTalksTest` |
| No word of a talk stands in a log, a notice, an SMS or on the live line | `NoWordsOutsideTest` |
| Old talks go in the night. A danger, a legal hold or an open complaint keeps them, on the person **or on whoever wrote the talk** | `EndOldTalksTest`; red first |
| A hold or a complaint that arrives in the same second as the night | `EndOldTalksRacesTest`, real connections |
| Deleting an account deletes no talk; the night does and asks about the other one. One door deletes a talk | `EndOldTalksTest` |
| The copy of a person's data gives the words only to whoever wrote them | `EndOldTalksTest`, `ExportTest` |
| Two at one moment: a press twice, two windows, danger and answer, end and line | `HelperRacesTest`, real connections |
| A talk of 500 lines costs no more queries than one of 5 | `QueryCountTest` |
| 360 px, large text, day and night, keyboard alone, contrast, danger with focus and 999 next, AI stopped in the middle | `helper.browser.test.tsx` in Chromium, the server replaced by samples |

"Red first" means: the test ran without the code and failed for the reason it is there for.

Each lock was taken out once. Without it the tests went red: the talk, sending, the answer, the end (`HelperRacesTest`), and in the night the two people (5 red), the trigger on complaints (4), the writer (3), the complaint (5).

## Looked at in a browser

PA-75 (first time, talk, danger), PA-76 (what goes to the doctor) and PA-77 (late, answered) in Chromium, 360 px, Bangla and English, day and night. The look found one fault: a very long word in a line pushed PA-76 out to 1,135 px. The test was red first, then it was repaired.

## Not run

- The pages against a running server with a real login. The server side of the same way is tested by `HelperPageTest`; the browser tests stand on samples.
- The weight of the pages after a full build and the whole browser project. The check of the pull request measures them.
- A screen reader by hand. The roles, the names and the focus are tested.
- The new Bangla was not read by a native reader.

## The runs

| Run | Commit | What | Result |
|---|---|---|---|
| 52907206431 | `b42859908`, before the merges | bookings, among others | 7,428 passed, 8 skipped, 2 failed |
| 52926720939 | `ad8900600`, `wp/join-11` merged | schema, AI, core, prescriptions, health, architecture, checks | 8,202 passed, 7 skipped; Larastan, Pint, types, lint and format clean |
| 52931505477 | `bf9d16355`, `wp/14b-rewards` merged | the same | 8,228 passed, 7 skipped, 2 failed; checks clean |
| 52931637347 | `bf9d16355` | all page tests | 504 files passed. The PHP part was cut off by the time limit and counts for nothing |
| 52937829431 | `a1ff10fc9`, last state of the base merged | accounts, foundation, sample data, settings, notices, checks | 4,378 passed, 3 skipped; checks clean |
| 52937939274 | `a1ff10fc9` | support, admin, doctors' portal, calls, unit tests, schema of WP-19 | 4,242 passed, 7 skipped |
| 52942951696 | `a7d335a9d`, `wp/join-12` merged | AI, core, schema, website, failed writes, sample data, architecture, checks | 9,587 passed, 3 skipped, 2 failed; checks clean |
| 52943055684 | `a7d335a9d` | accounts, support, bookings, foundation, doctors' portal, all page tests | green; 509 page test files |
| 52966923658 | `32e124b17`, the last state of `wp/join-12` merged | AI, settings, website, failed writes, the lists in the tests, architecture, checks | 2,977 passed, 3 skipped; checks clean |
| on this PC | `bf9d16355` | `helper.browser.test.tsx`, in two parts | 40 passed |

- 52907206431: the two failures were the lists of the pages with the recovery notice and of the live lines, which did not know the helper. Both are green in 52937829431. Bookings ran again in 52943055684, green.
- 52931505477: one failure was a list of settings that was merged wrongly; it is green in 52937829431. The other, `Wp19SchemaTest`, is not of 21a: on the empty table `slots` PostgreSQL sometimes takes another index. It was green in 52926720939 and 52937939274 and can go red again.
- 52942951696: one failure was a sentence of the page of consents, repaired in `wp/join-12`. The other was the guard over the doors of the office (`OfficeDoorsTest`), which met the doors of the helper. Those are a group of their own now with a rule as strict: every action behind them asks first whose talk it is. `HelperDoorsTest` walks through all of them as a stranger. With the question taken out of one action both went red.
- After `32e124b17` only this file was changed.
