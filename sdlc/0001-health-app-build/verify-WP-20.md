# Verify: WP-20a, our own AI service, the brief for the doctor, the page of the office

Reads `plan-WP-20.md`. Branch `wp/20a-ai-service`, 28 to 30 Dec 2026. PHP ran in one-off containers on test databases of this package alone. Nothing called a company outside; there is no key, and every word in the tests is made up.

| What | Result |
|---|---|
| Python tests of the service (150), ruff, mypy strict | green |
| Nine guards of the service broken on purpose, one by one (signature, age of a call, what is remembered after a start) | each is caught by a test |
| Walls of the container from inside (no way out, no right, nothing can be written, two secrets only, limits, no door) | 9 of 9 |
| Our server against the real container (`AiServiceContainerTest`) | 3 of 3 |
| Migration 020000: up, down, up again, the guards, the indexes with 500 rows | 146 of 146 |
| What the patient takes back, the brief, the page of the office, the health check | red first: 30 of 57; then 57 of 57 |
| Five main rules of the PHP side broken on purpose in six ways, one by one: an unsigned answer is believed (4 tests red), the DELETE goes out before the answer is stored (6), a 401 ends the task (2), the money of the day is not asked (1), the answer stands in the log (1), the message of the connection stands in the log (1) | 6 of 6 are caught |
| Races with two real connections, READ COMMITTED and REPEATABLE READ | 14 of 14 |
| The pages in a real browser (Chromium): the doctor's bookings with the brief, the office page of the AI also when it is away; 360 and 1440, bn and en, day and night, text of 130 %, axe with contrast | 40 of 40 |
| The job `ai` on GitHub (Linux), first run 52709818853: the Python tests, the image, the walls | green, 9 of 9 walls |
| Larastan over AI, Booking, Calls, Health, Crypto; Pint | no error |

## Not proven

- The first tests of the PHP client, the brief and the office page (commits d9e53434c to 2286d3139) were not seen red as a whole: `SignatureTest` cannot be loaded without the code, so that run stopped there.
- A real AI, real sound, a real doctor: none was tried. The practice AI hears nothing and answers from prepared scripts.
- The page in a real browser was not walked by a person.

# Verify: WP-20b, the AI that listens to the call and prepares the doctor's papers

Branch `wp/20b-listen`, 31 Dec 2026, with `wp/join-11` merged. Practice answers only: the reader of the sound stays shut while an AI company is outside. "Red" means the tests failed for the right reason on code without the thing they ask for; the runs are on GitHub.

| What | Red | Green |
|---|---|---|
| The text of a call and the three drafts on the server | run 52892788488, before the code | run 52924884352 |
| What the doctor said is proven by a line of the doctor's own track (`DoctorSaidTest`) | run 52924793199, `SaidWords` taken out | run 52924884352 |
| "Do not take X" is never a line of a prescription (`DoctorSaidTest`, `WorkAiTest`) | run 52924793199, `Forbidden` taken out: the medicine is proposed | run 52924884352 |
| A lead reads nothing about a consult of their own side: doctor, patient, family manager, caregiver (`AidsForOfficeTest`) | run 52924793199, the question taken out: 200 instead of 403, four times | run 52924884352 |
| The sentences of a call open for the office only by an open case that this reader works on (`AidsForOfficeTest`) | run 52903499663: eight wrong cases got 200 instead of 422 | run 52924884352 |
| An incident opens nothing for whoever wrote it down, with any login, also not the recording of 16b (`WatchTest`) | run 52924793199, before the repair | run 52924884352 |
| The proposals in the workspace, taken one by one by the doctor (`WorkAiTest`, page tests) | run 52900732736: 25 of 30, the routes were not there | run 52924884352 |
| The nightly end of old words goes in parts that fit its queue (`QueuesTest`, `EndOldAiWordsTest`) | run 52924793199: 900 seconds on a queue that waits 90 | run 52924884352, but for the name of a field |
| Large trial on 37b7a6095: AI, DoctorPortal, Schema, Calls, Admin, Architecture, Core/Settings and the five files of the CI rule | | 7,942 passed, 4 failed; the four are repaired, see the last trial |
| Page tests (504 files), Larastan, Pint, lint, types on 37b7a6095 | | green |
| The new pages in a real browser (Chromium), everything open: the proposals in the workspace, on a phone each part, and the two pages of the medical lead; 360 and 1440, bn and en, day and night, text of 130 %, axe with contrast | first look: a heading on the wrong level | 36 of 36 |
| The admin tests on 3507a1597 (run 52936418340) | | 720 of 720 |
| Last trial on 00b599614, with `wp/14b-rewards` merged (run 52931378411): AI, DoctorPortal, Schema, Calls, Prescriptions, Core, Accounts, Architecture and the rest of the CI rule; page tests (504 files), Larastan, Pint, lint, types | | 11,529 passed, 1 failed: `NotificationTablesTest`, not of this package, see below; pages and checks green |

## Not proven of 20b

- A real AI, real sound, a real doctor: none was tried. How well the sentences are heard and how good the drafts are, nobody knows yet; the practice AI answers from prepared scripts.
- The rules about the words of the doctor were tried on made up sentences in Bangla, Banglish and English. Ways to say "do not take it" that are not on the list are not caught; the doctor reads every line before taking it.
- A medicine written in Bangla letters does not match its brand in Latin letters: it is shown as not on our list.
- A patient who is heard in the microphone of the doctor counts as the doctor.
- Whether the page says enough when a complaint or a review leads to it: the links are there since 20c, but no medical lead has tried it.
- The page in a real browser was looked at in pictures and by axe, not walked by a person against the running server.
- `NotificationTablesTest` depended on the calendar. It is repaired in the base (`wp/14b-rewards` 11f26ee14), which is merged here; no large trial ran again after that merge, only five small files differ.

## WP-20c: the links, and a late piece

| What | Seen red | Green |
|---|---|---|
| The page of a complaint and of a quality review leads to what the AI wrote, with its case, only for a reader who may open it; the link is walked to its end. No link: another handler or nobody, a case about money, answered, or without a consult; an admin; a review that is done; the own side; consent taken back in the call | `AidsLinkTest` on fb55613f3 | 11 of 11 on a885741c6 |
| `DueDraftsJob` finds a piece that came after the three drafts, also when the word about it was lost, and one that was heard while the word to write was lost; it makes no job when nothing is new; nothing is written after the consult is closed or after a no | `DraftTest` on fb55613f3, 2 tests | with the file on a885741c6 |
| Trial on d03b53f5e (run 52941513637): AI, Support, Admin, Calls, Core, Ui, Architecture; 139 page test files | | 4,071 passed, 6 failed: `FailedWritesTest` had no value for the new address, repaired in join-12, green on a885741c6; pages green |
| The four yardsticks in the trial workflow | run 52942501754, with a wrong line in the copy of the contract | run 52942688990, with Pint, Larastan, lint and types on a3d54b2bf |

Not proven of 20c: no large trial and no Larastan ran after join-12 was merged; the two links were not looked at in a browser. A late piece in which nothing was said, or one that comes after the doctor began with the drafts, does not start new drafts, but it is looked at again every minute until the consult is closed or a day is over.
